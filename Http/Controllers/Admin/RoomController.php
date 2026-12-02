<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\HousekeepingTask;
use App\Models\HousekeepingTaskTemplate;
use App\Models\Room;
use App\Models\RoomAmenity;
use App\Models\RoomType;
use App\Services\BranchDatabaseManager;
use Carbon\Carbon;
use Illuminate\Http\Request;

class RoomController extends Controller
{
    public function index(Request $request)
    {
        $query = Room::with('branch')
            ->withCount(['bookings as active_guest_count' => fn($q) => $q->where('status', 'checked_in')])
            ->withCount(['housekeepingTasks as pending_hk_count' => fn($q) => $q->whereNotIn('status', ['confirmed'])]);

        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->status) {
            $query->where('status', $request->status);
        }
        if ($request->room_type) {
            $query->where('room_type', $request->room_type);
        }

        $rooms = $query->paginate(15);
        $branches = Branch::where('status', 'active')->get();
        return view('admin.rooms.index', compact('rooms', 'branches'));
    }

    private function getRoomTypes(): \Illuminate\Support\Collection
    {
        try {
            $types = RoomType::orderBy('sort_order')->orderBy('name')->get();
            if ($types->isNotEmpty()) {
                return $types;
            }
        } catch (\Throwable) {}

        // Fallback: build a plain collection from hardcoded names if no types configured yet
        return collect(['Single', 'Double', 'Suite', 'Deluxe', 'Penthouse'])
            ->map(fn($name) => (object)['name' => $name]);
    }

    public function create()
    {
        $branches  = Branch::where('status', 'active')->get();
        $amenities = $this->getAmenities();
        $roomTypes = $this->getRoomTypes();
        return view('admin.rooms.create', compact('branches', 'amenities', 'roomTypes'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'room_number' => 'required|string|max:20',
            'room_type' => 'required|string|max:50',
            'floor' => 'required|integer|min:0',
            'capacity' => 'required|integer|min:1',
            'price_per_night' => 'required|numeric|min:0',
            'non_ac_price_per_night' => 'nullable|numeric|min:0',
            'short_stay_enabled' => 'nullable|boolean',
            'short_stay_rates'   => 'nullable|array',
            'short_stay_rates.*.label' => 'required_with:short_stay_rates|string|max:50',
            'short_stay_rates.*.hours' => 'required_with:short_stay_rates|integer|min:1|max:23',
            'short_stay_rates.*.price' => 'required_with:short_stay_rates|numeric|min:0',
            'status' => 'required|in:available,occupied,maintenance,housekeeping',
            'amenities' => 'nullable|array',
            'description' => 'nullable|string',
        ]);

        if ($request->amenities) {
            $validated['amenities'] = $request->amenities;
        }

        $validated['short_stay_enabled'] = $request->boolean('short_stay_enabled');
        $validated['short_stay_rates'] = $this->parseShortStayRates($request);

        Room::create($validated);
        return redirect()->route('admin.rooms.index')->with('success', 'Room created successfully.');
    }

    public function show(Room $room)
    {
        $room->load(['branch', 'bookings.customer', 'housekeepingTasks', 'maintenanceRequests']);
        return view('admin.rooms.show', compact('room'));
    }

    public function edit(Room $room)
    {
        $branches        = Branch::where('status', 'active')->get();
        $amenities       = $this->getAmenities();
        $roomTypes       = $this->getRoomTypes();
        $allTemplates    = HousekeepingTaskTemplate::active()->get();
        $roomTemplateIds = $room->housekeepingTemplates()->pluck('housekeeping_task_templates.id')->toArray();
        return view('admin.rooms.edit', compact('room', 'branches', 'amenities', 'roomTypes', 'allTemplates', 'roomTemplateIds'));
    }

    public function update(Request $request, Room $room)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'room_number' => 'required|string|max:20',
            'room_type' => 'required|string|max:50',
            'floor' => 'required|integer|min:0',
            'capacity' => 'required|integer|min:1',
            'price_per_night' => 'required|numeric|min:0',
            'non_ac_price_per_night' => 'nullable|numeric|min:0',
            'short_stay_enabled' => 'nullable|boolean',
            'short_stay_rates'   => 'nullable|array',
            'short_stay_rates.*.label' => 'required_with:short_stay_rates|string|max:50',
            'short_stay_rates.*.hours' => 'required_with:short_stay_rates|integer|min:1|max:23',
            'short_stay_rates.*.price' => 'required_with:short_stay_rates|numeric|min:0',
            'status' => 'required|in:available,occupied,maintenance,housekeeping',
            'amenities' => 'nullable|array',
            'description' => 'nullable|string',
        ]);

        $validated['short_stay_enabled'] = $request->boolean('short_stay_enabled');
        $validated['short_stay_rates'] = $this->parseShortStayRates($request);

        $room->update($validated);
        $room->housekeepingTemplates()->sync($request->input('housekeeping_template_ids', []));
        return redirect()->route('admin.rooms.index')->with('success', 'Room updated successfully.');
    }

    public function updateStatus(Request $request, Room $room)
    {
        $request->validate(['status' => 'required|in:available,occupied,maintenance,housekeeping']);

        if ($room->bookings()->where('status', 'checked_in')->exists()) {
            return back()->with('error', "Room {$room->room_number} has an active checked-in guest. Check out the guest before changing the status.");
        }

        if ($request->status === 'available') {
            $pendingCount = HousekeepingTask::where('room_id', $room->id)
                ->whereNotIn('status', ['confirmed'])
                ->count();

            if ($pendingCount > 0) {
                return back()->with('error', "Room {$room->room_number} has {$pendingCount} unconfirmed housekeeping task(s). All tasks must be completed and confirmed by a manager before the room can be marked available.");
            }
        }

        $room->update(['status' => $request->status]);
        return back()->with('success', "Room {$room->room_number} status updated to " . ucfirst($request->status) . ".");
    }

    public function destroy(Room $room)
    {
        $room->delete();
        return redirect()->route('admin.rooms.index')->with('success', 'Room deleted successfully.');
    }

    private function parseShortStayRates(Request $request): ?array
    {
        if (!$request->boolean('short_stay_enabled')) {
            return null;
        }
        $rates = [];
        foreach ($request->input('short_stay_rates', []) as $row) {
            if (!empty($row['hours']) && isset($row['price'])) {
                $rates[] = [
                    'label' => trim($row['label'] ?? $row['hours'] . ' Hours'),
                    'hours' => (int) $row['hours'],
                    'price' => (float) $row['price'],
                ];
            }
        }
        return $rates ?: null;
    }

    private function getAmenities(): \Illuminate\Support\Collection
    {
        try {
            return RoomAmenity::orderBy('sort_order')->orderBy('name')->get();
        } catch (\Throwable) {
            return collect();
        }
    }

    public function byBranch(Request $request)
    {
        $request->validate(['branch_id' => 'required|exists:branches,id']);

        $branch = Branch::findOrFail($request->branch_id);
        app(BranchDatabaseManager::class)->configureBranchConnection($branch);

        $rooms = Room::where('branch_id', $request->branch_id)
            ->where('status', 'available')
            ->get()
            ->map(fn($room) => [
                'id'                    => $room->id,
                'room_number'           => $room->room_number,
                'room_type'             => ucfirst($room->room_type),
                'price_per_night'       => (float) $room->price_per_night,
                'non_ac_price_per_night'=> $room->non_ac_price_per_night ? (float) $room->non_ac_price_per_night : null,
                'has_ac_pricing'        => $room->hasAcPricing(),
                'floor'                 => $room->floor,
                'capacity'              => $room->capacity,
                'short_stay_enabled'    => (bool) $room->short_stay_enabled,
                'short_stay_rates'      => $room->short_stay_rates ?? [],
            ]);

        return response()->json(['rooms' => $rooms->values()]);
    }

    public function checkSingleAvailability(Request $request)
    {
        $request->validate([
            'room_id'        => 'required|integer',
            'check_in_date'  => 'required|date',
            'check_out_date' => 'nullable|date',
            'branch_id'      => 'required|exists:branches,id',
        ]);

        $branch = Branch::findOrFail($request->branch_id);
        app(BranchDatabaseManager::class)->configureBranchConnection($branch);

        $room = Room::findOrFail($request->room_id);

        if (in_array($room->status, ['maintenance', 'housekeeping'])) {
            return response()->json([
                'available' => false,
                'message'   => "Room {$room->room_number} is under {$room->status} and cannot be booked.",
            ]);
        }

        $checkOut = $request->check_out_date ?? '9999-12-31';
        $conflict = $room->conflictingBooking($request->check_in_date, $checkOut);

        if (!$conflict) {
            return response()->json(['available' => true]);
        }

        $softBlock = $conflict->check_out_date === null
            && $conflict->status === 'checked_in'
            && Carbon::parse($request->check_in_date)->gt(Carbon::today());

        if ($softBlock) {
            return response()->json([
                'available' => true,
                'warning'   => "Room has a current guest (#{$conflict->booking_number}) — staff must check them out before new guest arrives. Reservation will be saved.",
            ]);
        }

        $isOverstay = $conflict->status === 'checked_in'
            && $conflict->check_out_date
            && $conflict->check_out_date->lt(Carbon::today());

        $msg = $isOverstay
            ? "Overstaying guest (#{$conflict->booking_number}, due out {$conflict->check_out_date->format('d M Y')}) — stay overlaps new booking."
            : ($conflict->check_out_date === null
                ? "Guest currently checked in (#{$conflict->booking_number}) with no checkout date."
                : "Already booked (#{$conflict->booking_number}, {$conflict->check_in_date->format('d M Y')} – {$conflict->check_out_date->format('d M Y')}).");

        return response()->json([
            'available' => false,
            'message'   => $msg,
        ]);
    }

    public function checkAvailability(Request $request)
    {
        $request->validate([
            'check_in' => 'required|date',
            'check_out' => 'required|date|after:check_in',
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        $query = Room::where('status', 'available');
        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }

        $rooms = $query->get()->filter(fn($room) => $room->isAvailable($request->check_in, $request->check_out));

        return response()->json(['rooms' => $rooms->values()]);
    }
}
