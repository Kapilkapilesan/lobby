<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Room;
use Carbon\Carbon;
use Illuminate\Http\Request;

class CalendarController extends Controller
{
    public function index(Request $request)
    {
        $startDate = $request->date
            ? Carbon::parse($request->date)->startOfDay()
            : Carbon::today();

        $days    = collect(range(0, 13))->map(fn($i) => $startDate->copy()->addDays($i));
        $endDate = $days->last();

        $branches = Branch::where('status', 'active')->get();
        $branchId = $request->branch_id
            ?? auth()->user()->branch_id
            ?? session('active_branch_id')
            ?? $branches->first()?->id;

        $rooms = Room::where('branch_id', $branchId)
            ->orderBy('floor')
            ->orderBy('room_number')
            ->get();

        $bookings = Booking::with('customer')
            ->where('branch_id', $branchId)
            ->whereIn('status', ['reserved', 'confirmed', 'checked_in'])
            ->where('check_in_date', '<=', $endDate)
            ->where(function ($q) use ($startDate) {
                $q->whereNull('check_out_date')
                  ->orWhere('check_out_date', '>=', $startDate);
            })
            ->get()
            ->groupBy('room_id');

        // Pre-compute position data for each booking bar
        $calendarData = [];
        foreach ($rooms as $room) {
            $calendarData[$room->id] = [];
            foreach ($bookings->get($room->id, collect()) as $booking) {
                $bStart = (int) max(0, $startDate->diffInDays($booking->check_in_date->startOfDay(), false));
                $bEnd   = $booking->check_out_date
                    ? (int) min(14, $startDate->diffInDays($booking->check_out_date->startOfDay(), false))
                    : 14;

                if ($bEnd <= 0 || $bStart >= 14 || $bEnd <= $bStart) {
                    continue;
                }

                $calendarData[$room->id][] = [
                    'booking'    => $booking,
                    'left_pct'   => round(($bStart / 14) * 100, 4),
                    'width_pct'  => round((($bEnd - $bStart) / 14) * 100, 4),
                ];
            }
        }

        $customers = Customer::orderBy('first_name')->get(['id', 'first_name', 'last_name', 'phone']);

        return view('admin.calendar.index', compact(
            'rooms', 'calendarData', 'branches', 'branchId',
            'startDate', 'endDate', 'days', 'customers'
        ));
    }
}
