<?php

namespace App\Traits;

use App\Models\Booking;

trait SyncsBookingBill
{
    protected function syncBookingBill(Booking $booking): void
    {
        // Short-stay amounts are fixed package prices — recalculating by night would overwrite them.
        if ($booking->is_short_stay) {
            return;
        }

        $booking->refresh();
        $booking->load(['addonItems', 'bookingProducts', 'roomServiceOrders', 'chatOrders', 'vehicleRentals', 'room']);

        $room          = $booking->room;
        $acEnabled     = $booking->ac_enabled ?? true;
        $pricePerNight = (!$acEnabled && $room->hasAcPricing())
            ? (float) $room->non_ac_price_per_night
            : (float) $room->price_per_night;

        $nights             = $booking->isOpenEnded() ? 0 : $booking->nights;
        $roomTotal          = $booking->isOpenEnded() ? 0 : round($pricePerNight * $nights, 2);
        $priceSurcharge     = (float) ($booking->price_surcharge ?? 0);
        $addonTotal         = (float) $booking->addonItems->sum('total_price');
        $productTotal       = (float) $booking->bookingProducts->sum('total_selling');
        $vehicleRentalTotal = (float) $booking->vehicleRentals->sum('total_price');
        $roomServiceTotal   = (float) $booking->roomServiceOrders
            ->whereNotIn('status', ['cancelled'])
            ->sum('total_amount');

        $customRequestTotal = (float) $booking->chatOrders
            ->where('order_type', 'custom')
            ->where('status', 'confirmed')
            ->where('total_amount', '>', 0)
            ->sum('total_amount');

        $totalAmount = $roomTotal + $priceSurcharge + ($booking->extra_guest_charge ?? 0) + $addonTotal + $productTotal + $vehicleRentalTotal + $roomServiceTotal + $customRequestTotal;
        $finalAmount = max(0, $totalAmount - ($booking->discount_amount ?? 0));

        $booking->update([
            'total_amount' => $totalAmount,
            'final_amount' => $finalAmount,
        ]);

        if ($booking->invoice) {
            $acLabel = (!$acEnabled && $room->hasAcPricing()) ? ' (Non-AC)' : '';
            $items   = [];

            if ($booking->isOpenEnded()) {
                $items[] = ['description' => "Room {$room->room_number}{$acLabel} (open-ended — calculated at checkout)", 'amount' => 0];
            } else {
                $items[] = ['description' => "Room {$room->room_number}{$acLabel} ({$nights} nights)", 'amount' => $roomTotal + $priceSurcharge];
            }

            $extraGuests = max(0, ($booking->adults + $booking->children) - $room->capacity);
            if (($booking->extra_guest_charge ?? 0) > 0) {
                $items[] = ['description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests > 1 ? 's' : '') . ")", 'amount' => $booking->extra_guest_charge];
            }

            // Add-ons, products, and room service are rendered as dedicated sections on the invoice.

            $booking->invoice->update([
                'items'        => $items,
                'subtotal'     => $totalAmount,
                'total_amount' => $finalAmount,
            ]);
        }
    }
}
