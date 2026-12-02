<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Room;
use App\Models\RoomType;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class RoomTypeController extends Controller
{
    private function branchId(): int
    {
        return auth()->user()->branch_id ?? session('active_branch_id');
    }

    public function index()
    {
        $roomTypes = RoomType::where('branch_id', $this->branchId())
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();

        return view('admin.room-types.index', compact('roomTypes'));
    }

    public function create()
    {
        return view('admin.room-types.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'         => 'required|string|max:100',
            'max_occupancy'=> 'required|integer|min:1|max:20',
            'description'  => 'nullable|string|max:500',
            'image'        => 'nullable|image|max:4096',
            'sort_order'   => 'nullable|integer|min:0',
        ]);

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('room-types', 'public');
        }

        $validated['branch_id']   = $this->branchId();
        $validated['sort_order']  = $validated['sort_order'] ?? 0;

        RoomType::create($validated);

        return redirect()->route('admin.room-types.index')->with('success', 'Room type created.');
    }

    public function edit(RoomType $roomType)
    {
        return view('admin.room-types.edit', compact('roomType'));
    }

    public function update(Request $request, RoomType $roomType)
    {
        $validated = $request->validate([
            'name'         => 'required|string|max:100',
            'max_occupancy'=> 'required|integer|min:1|max:20',
            'description'  => 'nullable|string|max:500',
            'image'        => 'nullable|image|max:4096',
            'sort_order'   => 'nullable|integer|min:0',
        ]);

        if ($request->hasFile('image')) {
            if ($roomType->image) {
                Storage::disk('public')->delete($roomType->image);
            }
            $validated['image'] = $request->file('image')->store('room-types', 'public');
        }

        $roomType->update($validated);

        return redirect()->route('admin.room-types.index')->with('success', 'Room type updated.');
    }

    /**
     * Import distinct room_type values from existing rooms into the room_types table.
     */
    public function importFromRooms()
    {
        $branchId = $this->branchId();

        $fromRooms = Room::where('branch_id', $branchId)
            ->whereNotNull('room_type')
            ->where('room_type', '!=', '')
            ->distinct()
            ->pluck('room_type');

        $imported = 0;
        foreach ($fromRooms as $i => $name) {
            $alreadyExists = RoomType::where('branch_id', $branchId)
                ->whereRaw('LOWER(name) = ?', [strtolower(trim($name))])
                ->exists();

            if ($alreadyExists) {
                continue;
            }

            RoomType::create([
                'branch_id'     => $branchId,
                'name'          => ucfirst(trim($name)),
                'max_occupancy' => 2,
                'sort_order'    => $i,
            ]);
            $imported++;
        }

        $msg = $imported > 0
            ? "{$imported} room type(s) imported from existing rooms."
            : 'All room types are already listed — nothing to import.';

        return redirect()->route('admin.room-types.index')->with('success', $msg);
    }

    public function destroy(RoomType $roomType)
    {
        if ($roomType->image) {
            Storage::disk('public')->delete($roomType->image);
        }
        $roomType->delete();

        return redirect()->route('admin.room-types.index')->with('success', 'Room type deleted.');
    }
}
