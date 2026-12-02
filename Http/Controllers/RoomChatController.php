<?php

namespace App\Http\Controllers;

use App\Models\BookingAddon;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\VehicleRental;
use App\Models\Customer;
use Carbon\Carbon;
use App\Models\NotificationLog;
use App\Models\Product;
use App\Models\Room;
use App\Models\RoomChat;
use App\Models\RoomChatMessage;
use App\Models\RoomChatOrder;
use App\Models\RoomChatToken;
use App\Models\MenuCombo;
use App\Models\MenuItem;
use App\Models\Restaurant;
use App\Models\RoomService;
use App\Services\BranchDatabaseManager;
use App\Services\RoomChatAiService;
use App\Services\SmsService;
use Illuminate\Http\Request;

class RoomChatController extends Controller
{
    private const CURRENCY_SYMBOLS = [
        'LKR' => 'Rs.',
        'USD' => '$',
        'EUR' => '€',
        'GBP' => '£',
        'AED' => 'د.إ',
        'AUD' => 'A$',
        'SGD' => 'S$',
        'INR' => '₹',
        'JPY' => '¥',
        'CAD' => 'C$',
    ];

    public function show(string $token)
    {
        [$chat, $branch, $room, $booking] = $this->resolveFromToken($token);

        // If the QR token now belongs to a different booking, reset the chat
        $chat = $this->resetChatIfNewBooking($chat, $booking, $room, $branch);

        $messages       = $chat->verified ? $chat->messages()->get() : collect();
        $currencySymbol    = self::CURRENCY_SYMBOLS[$branch->currency ?? 'LKR'] ?? ($branch->currency ?? 'Rs.');
        $company           = app()->bound('current_company') ? app('current_company') : null;
        $hasRestaurantMenu = $company && $company->hasFeature('restaurant_menu');
        $hasVehicleRental  = $company && $company->hasFeature('vehicle_rental');

        return view('guest.room-chat', compact('chat', 'branch', 'room', 'booking', 'messages', 'token', 'currencySymbol', 'hasRestaurantMenu', 'hasVehicleRental'));
    }

    /**
     * Verify guest identity: last name must match the active booking.
     */
    public function verify(Request $request, string $token)
    {
        $request->validate(['last_name' => 'required|string|max:100']);

        [$chat, $branch, $room, $booking] = $this->resolveFromToken($token);
        $chat = $this->resetChatIfNewBooking($chat, $booking, $room, $branch);

        if (!$booking) {
            return response()->json(['error' => 'No active booking found for this room. Please contact the front desk.'], 422);
        }

        $customer = Customer::find($booking->customer_id);
        $lastName = $customer?->last_name ?? '';

        if (strtolower(trim($request->last_name)) !== strtolower(trim($lastName))) {
            return response()->json(['error' => 'Last name does not match our records. Please try again or contact reception.'], 422);
        }

        // Mark chat as verified for this booking session
        $chat->update([
            'verified'   => true,
            'guest_name' => trim(($customer->first_name ?? '') . ' ' . ($customer->last_name ?? '')),
        ]);

        // Inject an overstay notice if the guest is past their checkout date (once per session)
        $this->maybeInjectOverstayNotice($chat, $booking, $room);

        $messages = $chat->messages()->get(['id', 'sender', 'message', 'created_at']);

        return response()->json([
            'success'  => true,
            'messages' => $messages,
        ]);
    }

    public function sendMessage(Request $request, string $token)
    {
        $request->validate([
            'message' => 'required|string|max:1000',
            'lang'    => 'nullable|in:en,ta,si',
        ]);

        [$chat, $branch, $room, $booking] = $this->resolveFromToken($token);

        if (!$chat->verified) {
            return response()->json(['error' => 'Please verify your identity first.'], 403);
        }

        $isFirstMessage = $chat->messages()->where('sender', 'guest')->count() === 0;

        RoomChatMessage::create([
            'chat_id' => $chat->id,
            'sender'  => 'guest',
            'message' => $request->message,
        ]);

        $chat->update(['last_message_at' => now()]);

        // Build history for AI context (last 6 exchanges is enough)
        $history = $chat->messages()
            ->orderBy('created_at')
            ->latest()
            ->limit(12)
            ->get(['sender', 'message'])
            ->sortBy('created_at')
            ->values()
            ->toArray();

        // Only load the full menu catalogue when the guest is actually submitting
        // a cart order — keeps it out of the ~95 % of regular chat messages.
        $isOrderMessage = str_starts_with($request->message, "I'd like to order:");
        $availableItems = $isOrderMessage ? $this->loadAvailableItems() : [];
        $lang           = $request->input('lang', 'en');

        $result  = app(RoomChatAiService::class)->reply($branch, $room, $booking, $chat, $history, $request->message, $availableItems, $lang);
        $aiReply = $result['text'];
        $orders  = $result['orders'];

        $aiMessage = RoomChatMessage::create([
            'chat_id' => $chat->id,
            'sender'  => 'ai',
            'message' => $aiReply,
        ]);

        if ($isFirstMessage) {
            try {
                $guestLabel = $chat->guest_name ?: "Room {$room->room_number}";
                NotificationLog::create([
                    'type'    => 'room_chat',
                    'title'   => 'New Room Chat',
                    'message' => "{$guestLabel} started a chat from Room {$room->room_number}.",
                    'url'     => route('admin.room-chats.show', $chat->id),
                    'channel' => 'in_app',
                    'status'  => 'sent',
                    'sent_at' => now(),
                ]);
            } catch (\Throwable) {}
        }

        // Send SMS notifications for any orders placed via the AI
        if (!empty($orders)) {
            $this->sendChatOrderSms($branch, $room, $chat, $orders);

            // Also fire an in-app notification per order
            foreach ($orders as $order) {
                try {
                    $guestLabel = $chat->guest_name ?: "Room {$room->room_number}";
                    $isCustom   = $order->order_type === 'custom';
                    NotificationLog::create([
                        'type'    => 'chat_order',
                        'title'   => $isCustom ? 'New Guest Request' : 'New Chat Order',
                        'message' => $isCustom
                            ? "{$guestLabel} (Room {$room->room_number}) made a special request: \"{$order->custom_description}\"."
                            : "{$guestLabel} placed an order from Room {$room->room_number}: {$order->itemsSummary()}.",
                        'url'     => route('admin.bookings.show', $order->booking_id),
                        'channel' => 'in_app',
                        'status'  => 'sent',
                        'sent_at' => now(),
                    ]);
                } catch (\Throwable) {}
            }
        }

        return response()->json([
            'reply'   => $aiReply,
            'message' => [
                'id'         => $aiMessage->id,
                'sender'     => 'ai',
                'message'    => $aiReply,
                'created_at' => $aiMessage->created_at->toISOString(),
            ],
        ]);
    }

    public function getMessages(Request $request, string $token)
    {
        [$chat] = $this->resolveFromToken($token);

        if (!$chat->verified) {
            return response()->json([]);
        }

        $query = $chat->messages()->orderBy('created_at');

        if ($request->query('after')) {
            $query->where('id', '>', (int) $request->query('after'));
        }

        return response()->json($query->get(['id', 'sender', 'message', 'created_at', 'meta']));
    }

    /**
     * Guest confirms or declines a chargeable custom request.
     */
    public function respondCustomRequest(Request $request, string $token, int $orderId)
    {
        $request->validate(['action' => 'required|in:confirm,decline']);

        [$chat, $branch, $room, $booking] = $this->resolveFromToken($token);

        if (!$chat->verified) {
            return response()->json(['error' => 'Not verified.'], 403);
        }

        $order = RoomChatOrder::where('id', $orderId)
            ->where('chat_id', $chat->id)
            ->where('status', 'awaiting_confirmation')
            ->firstOrFail();

        $currencySymbol = self::CURRENCY_SYMBOLS[$branch->currency ?? 'LKR'] ?? ($branch->currency ?? 'Rs.');

        if ($request->action === 'confirm') {
            $order->update(['status' => 'confirmed', 'guest_confirmed' => true]);

            // Sync the bill to include this charge
            if ($booking) {
                app(\App\Http\Controllers\Admin\RoomChatOrderController::class)->syncBill($booking);
            }

            RoomChatMessage::create([
                'chat_id' => $chat->id,
                'sender'  => 'guest',
                'message' => 'I confirm the charge.',
            ]);

            RoomChatMessage::create([
                'chat_id' => $chat->id,
                'sender'  => 'ai',
                'message' => "Thank you for confirming! The charge of "
                    . $currencySymbol . number_format((float) $order->total_amount, 2)
                    . " for \"{$order->custom_description}\" has been added to your bill. We'll get right on it!",
            ]);

            // In-app notification
            try {
                $guestLabel = $chat->guest_name ?: "Room {$room->room_number}";
                NotificationLog::create([
                    'type'    => 'chat_order',
                    'title'   => 'Custom Request Confirmed',
                    'message' => "{$guestLabel} confirmed the charge for \"{$order->custom_description}\" — " . $currencySymbol . number_format((float) $order->total_amount, 2) . ".",
                    'url'     => route('admin.bookings.show', $order->booking_id),
                    'channel' => 'in_app',
                    'status'  => 'sent',
                    'sent_at' => now(),
                ]);
            } catch (\Throwable) {}

        } else {
            $order->update(['status' => 'rejected']);

            RoomChatMessage::create([
                'chat_id' => $chat->id,
                'sender'  => 'guest',
                'message' => 'I decline the charge.',
            ]);

            RoomChatMessage::create([
                'chat_id' => $chat->id,
                'sender'  => 'ai',
                'message' => "Understood, the request for \"{$order->custom_description}\" has been cancelled. Please contact the front desk if you'd like to discuss alternatives.",
            ]);
        }

        return response()->json(['success' => true]);
    }

    /**
     * Return the full menu (room service, products, add-ons) with image URLs.
     * Used by the guest visual menu UI.
     */
    public function menu(string $token)
    {
        [$chat, $branch] = $this->resolveFromToken($token);

        if (!$chat->verified) {
            return response()->json(['error' => 'Not verified.'], 403);
        }

        $withImage = fn($path) => $path ? asset('storage/' . $path) : null;

        $roomServices = RoomService::where('status', 'active')
            ->orderBy('category')->orderBy('name')
            ->get(['id', 'name', 'description', 'price', 'category', 'image'])
            ->map(fn($s) => array_merge($s->toArray(), ['image_url' => $withImage($s->image)]));

        $products = Product::where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'category', 'selling_price', 'image'])
            ->map(fn($p) => array_merge($p->toArray(), ['image_url' => $withImage($p->image)]));

        $addons = BookingAddon::where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')
            ->get(['id', 'name', 'price', 'image'])
            ->map(fn($a) => array_merge($a->toArray(), ['image_url' => $withImage($a->image)]));

        // Resolve company once for all feature checks
        $company           = app()->bound('current_company') ? app('current_company') : null;
        $hasVehicleRental  = $company && $company->hasFeature('vehicle_rental');
        $vehicleRentals    = $hasVehicleRental
            ? VehicleRental::where('is_active', true)
                ->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name', 'type', 'description', 'price_per_day', 'image'])
                ->map(fn($v) => array_merge($v->toArray(), ['image_url' => $withImage($v->image)]))
            : collect();

        // Group menu items and combos by restaurant (only if feature enabled for this company)
        $hasRestaurantMenu = $company && $company->hasFeature('restaurant_menu');

        $menuItems  = collect();
        $menuCombos = collect();

        if ($hasRestaurantMenu) {
            $restaurants = Restaurant::where('status', 'active')->orderBy('name')->get();

            $menuItems = $restaurants->map(fn($r) => [
                'restaurant_id'    => $r->id,
                'restaurant_name'  => $r->name,
                'restaurant_desc'  => $r->description,
                'restaurant_image' => $withImage($r->image),
                'items'            => MenuItem::where('restaurant_id', $r->id)
                    ->where('status', 'active')
                    ->with('category')
                    ->orderBy('name')
                    ->get()
                    ->map(fn($m) => [
                        'id'          => $m->id,
                        'name'        => $m->name,
                        'description' => $m->description,
                        'price'       => (float) $m->price,
                        'category'    => $m->category?->name ?? 'Other',
                        'image_url'   => $withImage($m->image),
                    ])->values(),
            ])->filter(fn($r) => $r['items']->isNotEmpty())->values();

            $menuCombos = $restaurants->map(fn($r) => [
                'restaurant_id'    => $r->id,
                'restaurant_name'  => $r->name,
                'restaurant_desc'  => $r->description,
                'restaurant_image' => $withImage($r->image),
                'combos'           => MenuCombo::where('restaurant_id', $r->id)
                    ->where('status', 'active')
                    ->orderBy('name')
                    ->get()
                    ->map(fn($c) => [
                        'id'          => $c->id,
                        'name'        => $c->name,
                        'description' => $c->description,
                        'price'       => (float) $c->price,
                        'combo_items' => $c->items ?? [],
                        'image_url'   => $withImage($c->image),
                    ])->values(),
            ])->filter(fn($r) => $r['combos']->isNotEmpty())->values();
        }

        return response()->json([
            'room_services'  => $roomServices,
            'products'       => $products,
            'addons'         => $addons,
            'vehicle_rentals'=> $vehicleRentals,
            'menu_items'     => $menuItems,
            'menu_combos'    => $menuCombos,
        ]);
    }

    // ─────────────────────────────────────────────────────────────────────────

    /**
     * Load active room service items, products, and add-ons for the AI to offer.
     */
    private function loadAvailableItems(): array
    {
        $company           = app()->bound('current_company') ? app('current_company') : null;
        $hasRestaurantMenu = $company && $company->hasFeature('restaurant_menu');

        $menuItems  = [];
        $menuCombos = [];

        if ($hasRestaurantMenu) {
            $menuItems = MenuItem::where('status', 'active')
                ->with(['category', 'restaurant'])
                ->orderBy('name')
                ->get()
                ->map(fn($m) => [
                    'id'          => $m->id,
                    'name'        => $m->name,
                    'price'       => (float) $m->price,
                    'category'    => $m->category?->name ?? 'Other',
                    'restaurant'  => $m->restaurant?->name ?? '',
                    'description' => $m->description,
                ])
                ->toArray();

            $menuCombos = MenuCombo::where('status', 'active')
                ->with('restaurant')
                ->orderBy('name')
                ->get()
                ->map(fn($c) => [
                    'id'         => $c->id,
                    'name'       => $c->name,
                    'price'      => (float) $c->price,
                    'restaurant' => $c->restaurant?->name ?? '',
                    'items'      => $c->items ?? [],
                ])
                ->toArray();
        }

        return [
            'room_services' => RoomService::where('status', 'active')
                ->orderBy('category')->orderBy('name')
                ->get(['id', 'name', 'price', 'category', 'description'])
                ->toArray(),
            'products' => Product::where('is_active', true)
                ->orderBy('name')
                ->get(['id', 'name', 'selling_price', 'category'])
                ->toArray(),
            'addons' => BookingAddon::where('is_active', true)
                ->orderBy('sort_order')->orderBy('name')
                ->get(['id', 'name', 'price'])
                ->toArray(),
            'vehicle_rentals' => ($company && $company->hasFeature('vehicle_rental'))
                ? VehicleRental::where('is_active', true)
                    ->orderBy('sort_order')->orderBy('name')
                    ->get(['id', 'name', 'type', 'price_per_day', 'description'])
                    ->toArray()
                : [],
            'menu_items'  => $menuItems,
            'menu_combos' => $menuCombos,
        ];
    }

    /**
     * Send SMS to configured staff numbers when a chat order is placed.
     */
    private function sendChatOrderSms(Branch $branch, Room $room, RoomChat $chat, array $orders): void
    {
        if (empty($branch->sms_chat_order_numbers)) {
            return;
        }

        $sms = new SmsService($branch);
        if (!$sms->isEnabled()) {
            return;
        }

        $numbers = array_filter(array_map('trim', explode(',', $branch->sms_chat_order_numbers)));
        if (empty($numbers)) {
            return;
        }

        $guestLabel = $chat->guest_name ?: "Guest";

        foreach ($orders as $order) {
            if ($order->order_type === 'custom') {
                $message = "[{$branch->name}] Room {$room->room_number} — {$guestLabel} made a special request: "
                    . "\"{$order->custom_description}\". Please review and approve or reject in the booking view.";
            } else {
                $message = "[{$branch->name}] Room {$room->room_number} — {$guestLabel} ordered via chat: "
                    . "{$order->itemsSummary()}. Total: " . number_format($order->total_amount, 2)
                    . ". Please confirm or reject in the booking view.";
            }

            foreach ($numbers as $number) {
                try {
                    $sms->send($number, $message);
                } catch (\Throwable) {}
            }
        }
    }

    /**
     * If the guest is in overstay and has not yet been notified in this chat session,
     * inject a warning message so it appears immediately after they verify.
     */
    private function maybeInjectOverstayNotice(RoomChat $chat, ?Booking $booking, Room $room): void
    {
        if (!$booking || !$booking->check_out_date) {
            return;
        }

        $isOverstay = $booking->check_out_date->lt(\Carbon\Carbon::today())
            && $booking->status === 'checked_in';

        if (!$isOverstay) {
            return;
        }

        // Only send once per chat session (avoid duplicate notices on re-verify)
        $alreadyNotified = $chat->messages()
            ->where('sender', 'ai')
            ->where('message', 'like', '%overstay%')
            ->exists();

        if ($alreadyNotified) {
            return;
        }

        $overstayDays = max(1, (int) $booking->check_out_date->diffInDays(\Carbon\Carbon::today()));
        $rate = $booking->ac_enabled === false && $room->hasAcPricing()
            ? (float) $room->non_ac_price_per_night
            : (float) $room->price_per_night;
        $overstayCharge  = number_format($overstayDays * $rate, 2);
        $checkoutFormatted = $booking->check_out_date->format('l, d M Y');

        RoomChatMessage::create([
            'chat_id' => $chat->id,
            'sender'  => 'ai',
            'message' => "⚠️ Overstay Notice: Your scheduled check-out was {$checkoutFormatted} "
                . "({$overstayDays} day(s) ago). An additional charge of {$overstayCharge} applies for the overstay period. "
                . "Please contact the front desk at your earliest convenience to settle your bill and arrange departure.",
        ]);
    }

    private function resolveFromToken(string $token): array
    {
        $tokenRecord = RoomChatToken::where('token', $token)->firstOrFail();
        $branch      = Branch::findOrFail($tokenRecord->branch_id);

        app(BranchDatabaseManager::class)->configureBranchConnection($branch);

        $room = Room::where('branch_id', $branch->id)
            ->findOrFail($tokenRecord->room_id);

        // Find the current active booking for this room.
        // A 'checked_in' booking is always active regardless of check_out_date
        // (guest may have extended past their original checkout date).
        $booking = Booking::where('room_id', $room->id)
            ->whereIn('status', ['confirmed', 'checked_in'])
            ->whereDate('check_in_date', '<=', now())
            ->where(function ($q) {
                $q->where('status', 'checked_in')
                  ->orWhereNull('check_out_date')
                  ->orWhereDate('check_out_date', '>=', now());
            })
            ->orderByDesc('check_in_date')
            ->first();

        $chat = RoomChat::firstOrCreate(
            ['token' => $token],
            [
                'room_id'    => $room->id,
                'branch_id'  => $branch->id,
                'booking_id' => $booking?->id,
                'verified'   => false,
            ]
        );

        return [$chat, $branch, $room, $booking];
    }

    /**
     * If the booking has changed since this chat was last used (new guest checked in),
     * reset the chat to a clean unverified state for the new guest.
     */
    private function resetChatIfNewBooking(RoomChat $chat, ?Booking $booking, Room $room, Branch $branch): RoomChat
    {
        $newBookingId = $booking?->id;

        // Chat was previously tied to a different booking → new guest, reset
        if ($chat->booking_id !== null && $chat->booking_id !== $newBookingId) {
            $chat->messages()->delete();
            $chat->update([
                'booking_id'      => $newBookingId,
                'verified'        => false,
                'guest_name'      => null,
                'last_message_at' => null,
            ]);
        }

        // Chat has no booking tied yet but one now exists → attach it
        if ($chat->booking_id === null && $newBookingId !== null) {
            $chat->update(['booking_id' => $newBookingId]);
        }

        return $chat->fresh();
    }
}
