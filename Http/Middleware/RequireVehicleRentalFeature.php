<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequireVehicleRentalFeature
{
    public function handle(Request $request, Closure $next)
    {
        $company = app()->bound('current_company') ? app('current_company') : null;

        if (!$company || !$company->hasFeature('vehicle_rental')) {
            abort(403, 'Vehicle Rentals is not available on your current plan.');
        }

        return $next($request);
    }
}
