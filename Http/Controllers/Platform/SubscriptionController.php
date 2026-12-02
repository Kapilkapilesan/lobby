<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Company;
use App\Models\Plan;
use App\Models\Subscription;
use Illuminate\Http\Request;

class SubscriptionController extends Controller
{
    public function index()
    {
        $subscriptions = Subscription::with(['company', 'plan'])
            ->latest()
            ->paginate(20);

        return view('platform.subscriptions.index', compact('subscriptions'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'company_id' => 'required|exists:companies,id',
            'plan_id' => 'required|exists:plans,id',
            'billing_cycle' => 'required|in:monthly,yearly',
        ]);

        $plan = Plan::find($validated['plan_id']);
        $amount = $validated['billing_cycle'] === 'yearly'
            ? $plan->price_yearly
            : $plan->price_monthly;

        // Cancel existing active subscription
        Subscription::where('company_id', $validated['company_id'])
            ->where('status', 'active')
            ->update(['status' => 'cancelled', 'cancelled_at' => now()]);

        $subscription = Subscription::create([
            'company_id' => $validated['company_id'],
            'plan_id' => $validated['plan_id'],
            'billing_cycle' => $validated['billing_cycle'],
            'status' => 'active',
            'starts_at' => now(),
            'amount' => $amount,
        ]);

        // Activate the company
        Company::find($validated['company_id'])->update(['status' => 'active']);

        return redirect()->route('platform.subscriptions.index')
            ->with('success', 'Subscription assigned successfully.');
    }

    public function cancel(Subscription $subscription)
    {
        $subscription->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
        ]);

        return redirect()->back()->with('success', 'Subscription cancelled.');
    }

    public function destroy(Subscription $subscription)
    {
        $subscription->delete();
        return redirect()->route('platform.subscriptions.index')
            ->with('success', 'Subscription deleted.');
    }
}
