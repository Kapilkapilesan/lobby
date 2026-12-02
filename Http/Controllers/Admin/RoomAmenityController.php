<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\RoomAmenity;
use Illuminate\Http\Request;

class RoomAmenityController extends Controller
{
    public function index()
    {
        $amenities = RoomAmenity::orderBy('sort_order')->orderBy('name')->get();
        return view('admin.rooms.amenities', compact('amenities'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:100',
            'icon'       => 'nullable|string|max:100',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $validated['branch_id'] = $this->branchId();
        $validated['sort_order'] = $validated['sort_order'] ?? 0;

        RoomAmenity::create($validated);

        return redirect()->back()->with('success', 'Amenity added.');
    }

    public function update(Request $request, RoomAmenity $roomAmenity)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:100',
            'icon'       => 'nullable|string|max:100',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $roomAmenity->update($validated);

        return redirect()->back()->with('success', 'Amenity updated.');
    }

    public function destroy(RoomAmenity $roomAmenity)
    {
        $roomAmenity->delete();
        return redirect()->back()->with('success', 'Amenity deleted.');
    }

    private function branchId(): ?int
    {
        return auth()->user()->branch_id ?? session('active_branch_id');
    }
}
