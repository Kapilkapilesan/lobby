<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\ConciergeRecommendation;
use Illuminate\Http\Request;

class ConciergeController extends Controller
{
    public function index(Request $request)
    {
        $query = ConciergeRecommendation::with('branch');

        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->category) {
            $query->where('category', $request->category);
        }

        $recommendations = $query->paginate(15);
        $branches = Branch::where('status', 'active')->get();
        return view('admin.concierge.index', compact('recommendations', 'branches'));
    }

    public function create()
    {
        $branches = Branch::where('status', 'active')->get();
        return view('admin.concierge.create', compact('branches'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'title' => 'required|string|max:255',
            'category' => 'required|in:dining,attraction,activity,transport,shopping',
            'description' => 'required|string',
            'address' => 'nullable|string',
            'rating' => 'nullable|numeric|min:0|max:5',
            'price_range' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
        ]);

        ConciergeRecommendation::create($validated);
        return redirect()->route('admin.concierge.index')->with('success', 'Recommendation added.');
    }

    public function show(ConciergeRecommendation $conciergeRecommendation)
    {
        $conciergeRecommendation->load('branch');
        return view('admin.concierge.show', compact('conciergeRecommendation'));
    }

    public function edit(ConciergeRecommendation $conciergeRecommendation)
    {
        $branches = Branch::where('status', 'active')->get();
        return view('admin.concierge.edit', compact('conciergeRecommendation', 'branches'));
    }

    public function update(Request $request, ConciergeRecommendation $conciergeRecommendation)
    {
        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'category' => 'required|in:dining,attraction,activity,transport,shopping',
            'description' => 'required|string',
            'address' => 'nullable|string',
            'rating' => 'nullable|numeric|min:0|max:5',
            'price_range' => 'nullable|string|max:50',
            'status' => 'required|in:active,inactive',
        ]);

        $conciergeRecommendation->update($validated);
        return redirect()->route('admin.concierge.index')->with('success', 'Recommendation updated.');
    }

    public function destroy(ConciergeRecommendation $conciergeRecommendation)
    {
        $conciergeRecommendation->delete();
        return redirect()->route('admin.concierge.index')->with('success', 'Recommendation deleted.');
    }
}
