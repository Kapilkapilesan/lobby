<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingAddon;
use App\Models\BookingAddonItem;
use App\Models\BookingProduct;
use App\Models\BookingVehicleRental;
use App\Models\Product;
use App\Models\VehicleRental;
use App\Models\RoomChatMessage;
use App\Models\RoomChatOrder;
use App\Models\RoomServiceOrder;
use App\Traits\SyncsBookingBill;
use Illuminate\Http\RedirectResponse;

class RoomChatOrderController extends Controller
{
    use SyncsBookingBill;

    public function confirm(Booking $booking, RoomChatOrder $chatOrder): RedirectResponse
    {
        if ($chatOrder->booking_id !== $booking->id || !$chatOrder->isPending()) {
            return back()->with('error', 'This order cannot be confirmed.');
        }

        match ($chatOrder->order_type) {
            'room_service'   => $this->confirmRoomService($chatOrder, $booking),
            'product'        => $this->confirmProducts($chatOrder, $booking),
            'addon'          => $this->confirmAddons($chatOrder, $booking),
            'vehicle_rental' => $this->confirmVehicleRentals($chatOrder, $booking),
            default          => null, // menu_item, menu_combo, custom handled elsewhere
        };

        $chatOrder->update(['status' => 'confirmed']);
        $this->syncBookingBill($booking);

        // Notify guest in chat
        if ($chat = $chatOrder->chat) {
            RoomChatMessage::create([
                'chat_id' => $chat->id,
                'sender'  => 'staff',
                'message' => "Your order has been confirmed: {$chatOrder->itemsSummary()}. Total: "
                    . number_format($chatOrder->total_amount, 2) . ". We'll take care of it right away!",
            ]);
        }

        return back()->with('success', 'Chat order confirmed and added to booking.');
    }

    /**
     * Staff approves a custom request — optionally sets a price.
     * If price > 0: sends the guest a confirmation request in chat (awaiting_confirmation).
     * If price = 0: confirms immediately (free service).
     */
    public function approveCustom(\Illuminate\Http\Request $request, Booking $booking, RoomChatOrder $chatOrder): RedirectResponse
    {
        if ($chatOrder->booking_id !== $booking->id || !$chatOrder->isPending() || !$chatOrder->isCustom()) {
            return back()->with('error', 'This request cannot be approved.');
        }

        $price = (float) ($request->input('staff_price', 0));
        $staffNote = $request->input('staff_note', '');

        if ($price > 0) {
            // Price set — ask guest to confirm before adding to bill
            $chatOrder->update([
                'status'      => 'awaiting_confirmation',
                'staff_price' => $price,
                'total_amount'=> $price,
                'notes'       => $staffNote ?: $chatOrder->notes,
            ]);

            if ($chat = $chatOrder->chat) {
                $currencyCode = $booking->room?->branch?->currency ?? 'LKR';
                $currencySymbols = ['LKR'=>'Rs.','USD'=>'$','EUR'=>'€','GBP'=>'£','AED'=>'د.إ','AUD'=>'A$','SGD'=>'S$','INR'=>'₹','JPY'=>'¥','CAD'=>'C$'];
                $currency = $currencySymbols[$currencyCode] ?? $currencyCode;
                RoomChatMessage::create([
                    'chat_id' => $chat->id,
                    'sender'  => 'staff',
                    'message' => "Your request has been reviewed: \"{$chatOrder->custom_description}\". "
                        . "There is a charge of {$currency}" . number_format($price, 2) . " for this service. "
                        . "Please confirm or decline below.",
                    'meta'    => [
                        'action'   => 'confirm_custom_request',
                        'order_id' => $chatOrder->id,
                        'amount'   => $price,
                        'currency' => $currency,
                        'description' => $chatOrder->custom_description,
                    ],
                ]);
            }

            return back()->with('success', 'Guest has been asked to confirm the charge.');
        }

        // Free — confirm immediately
        $chatOrder->update([
            'status'       => 'confirmed',
            'staff_price'  => 0,
            'total_amount' => 0,
            'notes'        => $staffNote ?: $chatOrder->notes,
        ]);

        if ($chat = $chatOrder->chat) {
            RoomChatMessage::create([
                'chat_id' => $chat->id,
                'sender'  => 'staff',
                'message' => "Your request has been approved: \"{$chatOrder->custom_description}\". "
                    . "We'll take care of it for you right away!",
            ]);
        }

        $this->syncBookingBill($booking);
        return back()->with('success', 'Custom request approved (no charge).');
    }

    public function reject(Booking $booking, RoomChatOrder $chatOrder): RedirectResponse
    {
        $rejectable = $chatOrder->booking_id === $booking->id
            && in_array($chatOrder->status, ['pending', 'awaiting_confirmation']);

        if (!$rejectable) {
            return back()->with('error', 'This order cannot be rejected.');
        }

        $chatOrder->update(['status' => 'rejected']);

        // Notify guest in chat
        if ($chat = $chatOrder->chat) {
            $desc = $chatOrder->isCustom()
                ? "\"{$chatOrder->custom_description}\""
                : $chatOrder->itemsSummary();

            RoomChatMessage::create([
                'chat_id' => $chat->id,
                'sender'  => 'staff',
                'message' => "We're sorry, but your request ({$desc}) could not be fulfilled at this time. Please contact the front desk if you need assistance.",
            ]);
        }

        return back()->with('success', 'Request rejected.');
    }

    // ── Public helper (callable from guest controller) ────────────────────────

    public function syncBill(Booking $booking): void
    {
        $this->syncBookingBill($booking);
    }

    // ── Private helpers ───────────────────────────────────────────────────────

    private function confirmRoomService(RoomChatOrder $order, Booking $booking): void
    {
        // Map chat order items to RoomServiceOrder format
        $items = collect($order->items)->map(fn($i) => [
            'service_id' => $i['id'],
            'name'       => $i['name'],
            'quantity'   => $i['quantity'],
            'unit_price' => $i['unit_price'],
            'total'      => $i['total'],
        ])->values()->all();

        RoomServiceOrder::create([
            'booking_id'   => $booking->id,
            'chat_order_id'=> $order->id,
            'items'        => $items,
            'total_amount' => $order->total_amount,
            'status'       => 'pending',
            'notes'        => $order->notes,
        ]);
    }

    private function confirmProducts(RoomChatOrder $order, Booking $booking): void
    {
        foreach ($order->items as $item) {
            $product = Product::find($item['id']);
            if (!$product) {
                continue;
            }

            $qty = (int) ($item['quantity'] ?? 1);

            if ($product->track_stock) {
                if ($product->stock_quantity < $qty) {
                    continue; // Skip if out of stock
                }
                $product->decrement('stock_quantity', $qty);
            }

            BookingProduct::create([
                'booking_id'    => $booking->id,
                'product_id'    => $product->id,
                'quantity'      => $qty,
                'cost_price'    => $product->cost_price,
                'selling_price' => $product->selling_price,
                'total_cost'    => round((float) $product->cost_price * $qty, 2),
                'total_selling' => round((float) $product->selling_price * $qty, 2),
            ]);
        }
    }

    private function confirmAddons(RoomChatOrder $order, Booking $booking): void
    {
        foreach ($order->items as $item) {
            $addon = BookingAddon::find($item['id']);
            if (!$addon) {
                continue;
            }

            $qty = (int) ($item['quantity'] ?? 1);

            BookingAddonItem::create([
                'booking_id'       => $booking->id,
                'booking_addon_id' => $addon->id,
                'quantity'         => $qty,
                'unit_price'       => (float) $addon->price,
                'total_price'      => round((float) $addon->price * $qty, 2),
            ]);
        }
    }

    private function confirmVehicleRentals(RoomChatOrder $order, Booking $booking): void
    {
        foreach ($order->items as $item) {
            $vehicle = VehicleRental::find($item['id']);
            if (!$vehicle) {
                continue;
            }

            // quantity = number of days for vehicle rentals
            $days      = (int) ($item['quantity'] ?? 1);
            $unitPrice = (float) $vehicle->price_per_day;

            BookingVehicleRental::create([
                'booking_id'        => $booking->id,
                'vehicle_rental_id' => $vehicle->id,
                'days'              => $days,
                'unit_price'        => $unitPrice,
                'total_price'       => round($unitPrice * $days, 2),
                'notes'             => $order->notes,
            ]);
        }
    }
}
