<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\HotelAccount;
use App\Models\Room;
use App\Models\Staff;
use App\Models\MaintenanceRequest;
use App\Models\HousekeepingTask;
use Illuminate\Http\Request;
use Carbon\Carbon;

class DashboardController extends Controller
{
    public function index(Request $request)
    {
        $today = today();
        $thisMonth = now()->startOfMonth();
        $user = auth()->user();
        $currentBranch = $request->get('current_branch');

        // For super admin with no active branch, show aggregate central stats
        $hasBranchConnection = $currentBranch !== null;

        if ($hasBranchConnection) {
            // Branch-specific queries using 'branch' connection (set by middleware)
            $totalBookings = Booking::count();
            $monthlyBookings = Booking::where('created_at', '>=', $thisMonth)->count();

            $totalRevenue = Booking::where('payment_status', 'paid')->sum('final_amount');
            $monthlyRevenue = Booking::where('payment_status', 'paid')
                ->where('created_at', '>=', $thisMonth)
                ->sum('final_amount');

            $totalRooms = Room::count();
            $occupiedRooms = Room::where('status', 'occupied')->count();
            $occupancyRate = $totalRooms > 0 ? round(($occupiedRooms / $totalRooms) * 100, 1) : 0;

            $todayCheckIns = Booking::whereDate('check_in_date', $today)->count();
            $todayCheckOuts = Booking::whereDate('check_out_date', $today)->count();

            $totalCustomers = Customer::count();
            $totalStaff = Staff::count();

            $pendingBookings = Booking::where('status', 'pending')->count();
            $pendingMaintenance = MaintenanceRequest::whereIn('status', ['reported', 'assigned'])->count();
            $pendingHousekeeping = HousekeepingTask::where('status', 'pending')->count();

            $recentBookings = Booking::with(['customer', 'room'])
                ->latest()
                ->take(10)
                ->get();

            $upcomingReservations = Booking::with(['customer', 'room'])
                ->where('status', 'reserved')
                ->where('check_in_date', '>=', $today)
                ->orderBy('check_in_date')
                ->take(10)
                ->get();

            $revenueChart = [];
            for ($i = 6; $i >= 0; $i--) {
                $date = Carbon::today()->subDays($i);
                $revenueChart[] = [
                    'date' => $date->format('M d'),
                    'revenue' => Booking::whereDate('created_at', $date)
                        ->where('payment_status', 'paid')
                        ->sum('final_amount'),
                ];
            }

            $roomsByType = Room::selectRaw('room_type, count(*) as total, sum(status = "available") as available')
                ->groupBy('room_type')
                ->get();

            $hotelAccounts = ($user->isAdminOrManager() || $user->hasPermission('hotel_money'))
                ? HotelAccount::all()
                : collect();
        } else {
            $upcomingReservations = collect();
            // Super admin with no active branch - show global/central stats
            $totalBookings = 0;
            $monthlyBookings = 0;
            $totalRevenue = 0;
            $monthlyRevenue = 0;
            $totalRooms = 0;
            $occupiedRooms = 0;
            $occupancyRate = 0;
            $todayCheckIns = 0;
            $todayCheckOuts = 0;
            $totalCustomers = 0;
            $totalStaff = 0;
            $pendingBookings = 0;
            $pendingMaintenance = 0;
            $pendingHousekeeping = 0;
            $recentBookings = collect();
            $revenueChart = [];
            for ($i = 6; $i >= 0; $i--) {
                $revenueChart[] = ['date' => Carbon::today()->subDays($i)->format('M d'), 'revenue' => 0];
            }
            $roomsByType = collect();
            $hotelAccounts = collect();
            $upcomingReservations = collect();
        }

        // Central DB stats (always available)
        $totalBranches = Branch::where('status', 'active')->count();

        return view('admin.dashboard', compact(
            'totalBookings', 'monthlyBookings', 'totalRevenue', 'monthlyRevenue',
            'occupancyRate', 'occupiedRooms', 'totalRooms',
            'todayCheckIns', 'todayCheckOuts', 'totalCustomers', 'totalStaff',
            'totalBranches', 'pendingBookings', 'pendingMaintenance', 'pendingHousekeeping',
            'recentBookings', 'upcomingReservations', 'revenueChart', 'roomsByType', 'hotelAccounts',
            'currentBranch'
        ));
    }
}
