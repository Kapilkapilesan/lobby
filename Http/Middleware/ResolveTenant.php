<?php

namespace App\Http\Middleware;

use App\Models\Company;
use App\Services\CompanyDatabaseManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Config;

class ResolveTenant
{
    public function __construct(private CompanyDatabaseManager $manager) {}

    public function handle(Request $request, Closure $next)
    {
        $host = $request->getHost();

        // 1. Check custom domain first (e.g. cms.istay.lk)
        $company = Company::where('custom_domain', $host)->where('status', '!=', 'cancelled')->first();

        // 2. Fall back to subdomain resolution
        if (!$company) {
            // TENANT_BASE_DOMAIN lets you decouple the tenant subdomain root
            // from APP_URL. E.g. APP_URL=https://app.lobby.lk but tenants live
            // at *.lobby.lk → set TENANT_BASE_DOMAIN=lobby.lk
            $baseDomain = config('app.tenant_base_domain')
                ?: parse_url(config('app.url'), PHP_URL_HOST);

            $subdomain = null;
            if ($baseDomain && str_ends_with($host, '.' . $baseDomain)) {
                $subdomain = str_replace('.' . $baseDomain, '', $host);
            }

            // Skip platform admin subdomain or no subdomain
            if (empty($subdomain) || $subdomain === 'app') {
                return $next($request);
            }

            $company = Company::where('slug', $subdomain)->where('status', '!=', 'cancelled')->first();
        }

        if (!$company) {
            abort(404, 'Company not found.');
        }

        if ($company->status === 'suspended') {
            abort(403, 'This account has been suspended. Please contact support.');
        }

        // Configure company DB connection
        $this->manager->configureCompanyConnection($company);

        // Point auth to the company DB so company users can log in.
        // Use the eloquent driver so auth()->user() returns the User model
        // (with isSuperAdmin(), isAdmin(), etc.) rather than a GenericUser.
        Config::set('auth.providers.users.driver', 'eloquent');
        Config::set('auth.providers.users.model', \App\Models\User::class);
        Auth::forgetGuards();

        // Override the singleton with the resolved company for this request
        App::instance('current_company', $company);

        return $next($request);
    }
}
