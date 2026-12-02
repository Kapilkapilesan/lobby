<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Review;
use Illuminate\Http\Request;

class ReviewController extends Controller
{
    public function index(Request $request)
    {
        $query = Review::with(['customer', 'branch', 'booking']);

        if ($request->status) {
            $query->where('status', $request->status);
        }
        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }

        $reviews = $query->latest()->paginate(15);
        $avgRating = Review::where('status', 'approved')->avg('rating');
        return view('admin.reviews.index', compact('reviews', 'avgRating'));
    }

    public function show(Review $review)
    {
        $review->load(['customer', 'branch', 'booking.room']);
        return view('admin.reviews.show', compact('review'));
    }

    public function approve(Review $review)
    {
        $review->update(['status' => 'approved']);
        return back()->with('success', 'Review approved.');
    }

    public function reject(Review $review)
    {
        $review->update(['status' => 'rejected']);
        return back()->with('success', 'Review rejected.');
    }

    public function destroy(Review $review)
    {
        $review->delete();
        return redirect()->route('admin.reviews.index')->with('success', 'Review deleted.');
    }
}
