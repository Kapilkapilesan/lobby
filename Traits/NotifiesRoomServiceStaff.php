<?php

namespace App\Traits;

use App\Models\Booking;
use App\Models\RoomServiceAssignment;
use App\Models\RoomServiceOrder;
use App\Services\SmsService;
use Illuminate\Support\Facades\Log;

trait NotifiesRoomServiceStaff
{
    protected function notifyAssignedStaff(Booking $booking, RoomServiceOrder $order): void
    {
        try {
            $branch = $booking->branch ?? $booking->room?->branch;
            if (!$branch) return;

            $sms = SmsService::forBranch($branch);
            if (!$sms->isEnabled()) return;

            $roomNumber   = $booking->room->room_number ?? 'N/A';
            $bookingNum   = $booking->booking_number;
            $totalAmount  = number_format($order->total_amount, 2);
            $itemsSummary = collect($order->items ?? [])
                ->map(fn($i) => ($i['name'] ?? '') . ' x' . ($i['quantity'] ?? 1))
                ->join(', ');

            $onDuty = RoomServiceAssignment::where('is_active', true)
                ->get()
                ->filter(fn($a) => $a->isOnDutyToday());

            foreach ($onDuty as $assignment) {
                $sms->sendRoomServiceOrder(
                    $assignment->phone,
                    $bookingNum,
                    $roomNumber,
                    $itemsSummary,
                    $totalAmount
                );
            }
        } catch (\Throwable $e) {
            Log::error('Room service SMS failed: ' . $e->getMessage(), [
                'booking_id' => $booking->id,
                'order_id'   => $order->id,
            ]);
        }
    }
}
