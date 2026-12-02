<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Plan;
use App\Models\Subscription;

class DashboardController extends Controller
{
    public function index()
    {
        $totalCompanies = Company::count();
        $activeCompanies = Company::where('status', 'active')->count();
        $trialCompanies = Company::where('status', 'trial')->count();
        $suspendedCompanies = Company::where('status', 'suspended')->count();

        $activeSubscriptions = Subscription::where('status', 'active')->count();

        $mrr = Subscription::where('status', 'active')
            ->where('billing_cycle', 'monthly')
            ->sum('amount');

        $yearlyRevenue = Subscription::where('status', 'active')
            ->where('billing_cycle', 'yearly')
            ->sum('amount');

        $mrrFromYearly = $yearlyRevenue / 12;
        $totalMrr = $mrr + $mrrFromYearly;

        $recentCompanies = Company::with('activeSubscription.plan')
            ->latest()
            ->take(5)
            ->get();

        $planStats = Plan::withCount(['subscriptions' => function ($q) {
            $q->where('status', 'active');
        }])->get();

        return view('platform.dashboard', compact(
            'totalCompanies', 'activeCompanies', 'trialCompanies', 'suspendedCompanies',
            'activeSubscriptions', 'totalMrr', 'recentCompanies', 'planStats'
        ));
    }
}
