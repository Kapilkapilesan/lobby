<?php

namespace App\Http\Middleware;

use App\Models\StaffAttendance;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireStaffPunchedIn
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        // Only applies to staff-role users
        if (!$user || !$user->isStaff()) {
            return $next($request);
        }

        // Allow logout so they're never fully trapped
        if ($request->routeIs('logout')) {
            return $next($request);
        }

        $staff = $user->staff;

        // If no staff record exists, let admins handle it normally
        if (!$staff) {
            return $next($request);
        }

        $isPunchedIn = StaffAttendance::where('staff_id', $staff->id)
            ->whereNull('punch_out')
            ->whereDate('punch_in', today())
            ->exists();

        if (!$isPunchedIn) {
            if ($request->expectsJson()) {
                return response()->json(['error' => 'You must be clocked in to access the system.'], 403);
            }

            return redirect()->route('admin.not-clocked-in');
        }

        return $next($request);
    }
}
