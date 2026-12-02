<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class StaffPermission
{
    /**
     * Module definitions — maps a permission key to a human label.
     */
    public static array $modules = [
        'bookings'      => 'Bookings',
        'customers'     => 'Customers',
        'payments'      => 'Payments',
        'cash_deposits' => 'Cash Deposits',
        'petty_cash'    => 'Petty Cash',
        'hotel_expenses'=> 'Hotel Expenses',
        'hotel_money'   => 'Hotel Money & Accounts',
        'rooms'         => 'Rooms',
        'housekeeping'  => 'Housekeeping',
        'maintenance'   => 'Maintenance',
        'room_service'  => 'Room Service',
        'staff_tasks'   => 'Staff Tasks',
        'reports'       => 'Reports',
        'products'      => 'Products & Add-ons',
        'staff'         => 'Staff Management',
        'loyalty'       => 'Loyalty',
        'concierge'     => 'Concierge',
        'calls'         => 'Incoming Calls',
        'support'       => 'Support',
        'reviews'       => 'Reviews',
        'energy'        => 'Energy / Meters',
        'settings'      => 'Settings',
    ];

    /**
     * Grouped layout for the permissions UI.
     */
    public static array $groups = [
        'Reservations'   => ['bookings', 'customers', 'rooms', 'products'],
        'Finance'        => ['payments', 'hotel_expenses', 'cash_deposits', 'petty_cash', 'hotel_money'],
        'Operations'     => ['housekeeping', 'maintenance', 'room_service', 'staff_tasks', 'staff'],
        'Guest Services' => ['calls', 'support', 'reviews', 'loyalty', 'concierge'],
        'Analytics'      => ['reports', 'energy'],
        'System'         => ['settings'],
    ];

    public function handle(Request $request, Closure $next, string $module): Response
    {
        $user = auth()->user();

        if (!$user) {
            return redirect()->route('login');
        }

        // Admins and managers bypass all permission checks
        if ($user->isAdminOrManager()) {
            return $next($request);
        }

        if (!$user->hasPermission($module)) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'Access denied.'], 403);
            }

            return redirect()->route('admin.dashboard')
                ->with('error', 'You do not have access to ' . (self::$modules[$module] ?? $module) . '.');
        }

        return $next($request);
    }
}
