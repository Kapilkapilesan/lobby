<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

class RequireRestaurantMenuFeature
{
    public function handle(Request $request, Closure $next)
    {
        $company = app()->bound('current_company') ? app('current_company') : null;

        if (!$company || !$company->hasFeature('restaurant_menu')) {
            abort(403, 'Restaurant & Menu Management is not available on your current plan.');
        }

        return $next($request);
    }
}
