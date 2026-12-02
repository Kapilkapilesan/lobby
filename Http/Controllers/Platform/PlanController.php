<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use Illuminate\Http\Request;

class PlanController extends Controller
{
    public function index()
    {
        $plans = Plan::withCount('subscriptions')->latest()->get();
        return view('platform.plans.index', compact('plans'));
    }

    public function create()
    {
        $availableFeatures = \App\Models\Plan::availableFeatures();
        return view('platform.plans.create', compact('availableFeatures'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'required|string|max:100|unique:plans,slug|regex:/^[a-z0-9\-]+$/',
            'price_monthly' => 'required|numeric|min:0',
            'price_yearly' => 'required|numeric|min:0',
            'max_branches' => 'required|integer|min:-1',
            'max_users' => 'required|integer|min:-1',
            'max_rooms' => 'required|integer|min:-1',
            'features' => 'nullable|array',
            'is_active' => 'boolean',
        ]);

        $validated['is_active'] = $request->boolean('is_active', true);

        Plan::create($validated);

        return redirect()->route('platform.plans.index')
            ->with('success', 'Plan created successfully.');
    }

    public function edit(Plan $plan)
    {
        $availableFeatures = \App\Models\Plan::availableFeatures();
        return view('platform.plans.edit', compact('plan', 'availableFeatures'));
    }

    public function update(Request $request, Plan $plan)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'price_monthly' => 'required|numeric|min:0',
            'price_yearly' => 'required|numeric|min:0',
            'max_branches' => 'required|integer|min:-1',
            'max_users' => 'required|integer|min:-1',
            'max_rooms' => 'required|integer|min:-1',
            'features' => 'nullable|array',
            'is_active' => 'boolean',
        ]);

        $validated['is_active'] = $request->boolean('is_active', true);

        $plan->update($validated);

        return redirect()->route('platform.plans.index')
            ->with('success', 'Plan updated successfully.');
    }

    public function destroy(Plan $plan)
    {
        if ($plan->subscriptions()->where('status', 'active')->exists()) {
            return redirect()->back()
                ->with('error', 'Cannot delete a plan with active subscriptions.');
        }

        $plan->delete();
        return redirect()->route('platform.plans.index')
            ->with('success', 'Plan deleted successfully.');
    }
}
