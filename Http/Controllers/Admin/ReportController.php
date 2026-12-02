<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingAddonItem;
use App\Models\BookingProduct;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\Payment;
use App\Models\Room;
use App\Models\RoomServiceOrder;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ReportController extends Controller
{
    public function index()
    {
        return view('admin.reports.index');
    }

    public function occupancy(Request $request)
    {
        $startDate = $request->start_date ? Carbon::parse($request->start_date) : Carbon::now()->startOfMonth();
        $endDate = $request->end_date ? Carbon::parse($request->end_date) : Carbon::now()->endOfMonth();
        $branchId = $request->branch_id;

        $totalRooms = Room::when($branchId, fn($q) => $q->where('branch_id', $branchId))->count();

        $occupancyData = Booking::selectRaw('DATE(check_in_date) as date, COUNT(*) as bookings')
            ->whereIn('status', ['confirmed', 'checked_in', 'checked_out'])
            ->whereBetween('check_in_date', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $branches = Branch::where('status', 'active')->get();

        // Average occupancy rate
        $totalBookings = Booking::whereIn('status', ['confirmed', 'checked_in', 'checked_out'])
            ->whereBetween('check_in_date', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
            ->count();

        $days = $startDate->diffInDays($endDate) + 1;
        $avgOccupancy = $totalRooms > 0 ? round(($totalBookings / ($totalRooms * $days)) * 100, 1) : 0;

        return view('admin.reports.occupancy', compact(
            'occupancyData', 'branches', 'avgOccupancy', 'totalRooms',
            'startDate', 'endDate', 'branchId'
        ));
    }

    public function revenue(Request $request)
    {
        $startDate = $request->start_date ? Carbon::parse($request->start_date) : Carbon::now()->startOfMonth();
        $endDate   = $request->end_date   ? Carbon::parse($request->end_date)->endOfDay() : Carbon::now()->endOfMonth();
        $branchId  = $request->branch_id;

        // ── Room revenue (paid bookings) ──────────────────────────────────
        $revenueData = Booking::selectRaw('DATE(created_at) as date, SUM(final_amount) as revenue, COUNT(*) as bookings')
            ->where('payment_status', 'paid')
            ->whereBetween('created_at', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $roomRevenue   = $revenueData->sum('revenue');
        $totalBookings = $revenueData->sum('bookings');

        // Revenue by room type
        $revenueByType = Booking::join('rooms', 'bookings.room_id', '=', 'rooms.id')
            ->selectRaw('rooms.room_type, SUM(bookings.final_amount) as revenue, COUNT(*) as bookings')
            ->where('bookings.payment_status', 'paid')
            ->whereBetween('bookings.created_at', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('bookings.branch_id', $branchId))
            ->groupBy('rooms.room_type')
            ->get();

        // ── Product sales ─────────────────────────────────────────────────
        $productStats = BookingProduct::join('bookings', 'booking_products.booking_id', '=', 'bookings.id')
            ->whereBetween('bookings.created_at', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('bookings.branch_id', $branchId))
            ->selectRaw('
                COALESCE(SUM(booking_products.total_selling), 0) as revenue,
                COALESCE(SUM(booking_products.total_cost), 0)    as cost,
                COALESCE(SUM(booking_products.total_selling - booking_products.total_cost), 0) as profit,
                COUNT(*) as items_sold
            ')->first();

        $productByItem = BookingProduct::join('bookings', 'booking_products.booking_id', '=', 'bookings.id')
            ->join('products', 'booking_products.product_id', '=', 'products.id')
            ->whereBetween('bookings.created_at', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('bookings.branch_id', $branchId))
            ->selectRaw('
                products.name,
                SUM(booking_products.quantity)     as qty,
                SUM(booking_products.total_selling) as revenue,
                SUM(booking_products.total_selling - booking_products.total_cost) as profit
            ')
            ->groupBy('products.id', 'products.name')
            ->orderByDesc('revenue')
            ->get();

        // ── Add-on revenue ────────────────────────────────────────────────
        $addonStats = BookingAddonItem::join('bookings', 'booking_addon_items.booking_id', '=', 'bookings.id')
            ->whereBetween('bookings.created_at', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('bookings.branch_id', $branchId))
            ->selectRaw('
                COALESCE(SUM(booking_addon_items.total_price), 0) as revenue,
                COUNT(*) as items_sold
            ')->first();

        $addonByItem = BookingAddonItem::join('bookings', 'booking_addon_items.booking_id', '=', 'bookings.id')
            ->join('booking_addons', 'booking_addon_items.booking_addon_id', '=', 'booking_addons.id')
            ->whereBetween('bookings.created_at', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('bookings.branch_id', $branchId))
            ->selectRaw('
                booking_addons.name,
                SUM(booking_addon_items.quantity)   as qty,
                SUM(booking_addon_items.total_price) as revenue
            ')
            ->groupBy('booking_addons.id', 'booking_addons.name')
            ->orderByDesc('revenue')
            ->get();

        // ── Room service revenue ──────────────────────────────────────────
        $roomServiceStats = RoomServiceOrder::join('bookings', 'room_service_orders.booking_id', '=', 'bookings.id')
            ->where('room_service_orders.status', '!=', 'cancelled')
            ->whereBetween('bookings.created_at', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('bookings.branch_id', $branchId))
            ->selectRaw('
                COALESCE(SUM(room_service_orders.total_amount), 0) as revenue,
                COUNT(*) as orders
            ')->first();

        // ── Totals ────────────────────────────────────────────────────────
        $productRevenue     = (float) $productStats->revenue;
        $addonRevenue       = (float) $addonStats->revenue;
        $roomServiceRevenue = (float) $roomServiceStats->revenue;
        $totalRevenue       = $roomRevenue + $productRevenue + $addonRevenue + $roomServiceRevenue;
        $avgPerBooking      = $totalBookings > 0 ? $roomRevenue / $totalBookings : 0;

        $branches = Branch::where('status', 'active')->get();

        return view('admin.reports.revenue', compact(
            'revenueData', 'totalRevenue', 'totalBookings', 'avgPerBooking',
            'roomRevenue', 'revenueByType',
            'productRevenue', 'productStats', 'productByItem',
            'addonRevenue', 'addonStats', 'addonByItem',
            'roomServiceRevenue', 'roomServiceStats',
            'branches', 'startDate', 'endDate', 'branchId'
        ));
    }

    public function customers(Request $request)
    {
        // Demographics
        $byNationality = Customer::selectRaw('nationality, COUNT(*) as count')
            ->whereNotNull('nationality')
            ->groupBy('nationality')
            ->orderByDesc('count')
            ->take(10)
            ->get();

        $newCustomers = Customer::selectRaw('DATE(created_at) as date, COUNT(*) as count')
            ->whereBetween('created_at', [now()->subDays(30), now()])
            ->groupBy('date')
            ->orderBy('date')
            ->get();

        $topCustomers = Customer::withCount('bookings')
            ->withSum('bookings as total_spent', 'final_amount')
            ->orderByDesc('bookings_count')
            ->take(10)
            ->get();

        $loyaltyStats = Customer::selectRaw('SUM(loyalty_points) as total_points, AVG(loyalty_points) as avg_points, COUNT(*) as customers')
            ->first();

        return view('admin.reports.customers', compact('byNationality', 'newCustomers', 'topCustomers', 'loyaltyStats'));
    }
}
