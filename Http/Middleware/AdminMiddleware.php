<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class AdminMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        if (!Auth::check()) {
            return redirect()->route('login');
        }

        $user = Auth::user();

        // Super admin belongs to the platform only — redirect to platform dashboard
        if ($user->role === 'super_admin') {
            return redirect()->route('platform.dashboard');
        }

        if (!in_array($user->role, ['company_admin', 'branch_admin', 'branch_manager', 'branch_staff', 'admin', 'manager', 'staff'])) {
            abort(403, 'Access denied.');
        }

        return $next($request);
    }
}
