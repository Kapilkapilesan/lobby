<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingVehicleRental;
use App\Models\VehicleRental;
use App\Services\TenantContext;
use App\Traits\SyncsBookingBill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class VehicleRentalController extends Controller
{
    use SyncsBookingBill;

    // ── Catalog management (Settings) ─────────────────────────────────────────

    public function index()
    {
        $vehicles = VehicleRental::orderBy('sort_order')->orderBy('name')->get();
        return view('admin.vehicle-rentals.index', compact('vehicles'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'          => 'required|string|max:100',
            'type'          => 'required|in:car,bike,three_wheeler',
            'description'   => 'nullable|string|max:500',
            'price_per_day' => 'required|numeric|min:0',
            'image'         => 'nullable|image|max:4096',
            'is_active'     => 'nullable|boolean',
            'sort_order'    => 'nullable|integer|min:0',
        ]);

        $validated['branch_id']  = $this->branchId();
        $validated['is_active']  = $request->boolean('is_active', true);
        $validated['sort_order'] = $validated['sort_order'] ?? 0;

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('vehicle-rentals', 'public');
        }

        VehicleRental::create($validated);

        return redirect()->back()->with('success', 'Vehicle rental created.');
    }

    public function update(Request $request, VehicleRental $vehicleRental)
    {
        $validated = $request->validate([
            'name'          => 'required|string|max:100',
            'type'          => 'required|in:car,bike,three_wheeler',
            'description'   => 'nullable|string|max:500',
            'price_per_day' => 'required|numeric|min:0',
            'image'         => 'nullable|image|max:4096',
            'is_active'     => 'nullable|boolean',
            'sort_order'    => 'nullable|integer|min:0',
        ]);

        $validated['is_active'] = $request->boolean('is_active', true);

        if ($request->hasFile('image')) {
            if ($vehicleRental->image) {
                Storage::disk('public')->delete($vehicleRental->image);
            }
            $validated['image'] = $request->file('image')->store('vehicle-rentals', 'public');
        }

        $vehicleRental->update($validated);

        return redirect()->back()->with('success', 'Vehicle rental updated.');
    }

    public function destroy(VehicleRental $vehicleRental)
    {
        if ($vehicleRental->image) {
            Storage::disk('public')->delete($vehicleRental->image);
        }
        $vehicleRental->delete();
        return redirect()->back()->with('success', 'Vehicle rental deleted.');
    }

    // ── Per-booking add / remove ───────────────────────────────────────────────

    public function addToBooking(Request $request, Booking $booking)
    {
        $branchConn = app(TenantContext::class)->getBranchConnection();
        $request->validate([
            'vehicle_rental_id' => "required|exists:{$branchConn}.vehicle_rentals,id",
            'days'              => 'required|integer|min:1',
            'notes'             => 'nullable|string|max:500',
        ]);

        $vehicle   = VehicleRental::findOrFail($request->vehicle_rental_id);
        $days      = (int) $request->days;
        $unitPrice = (float) $vehicle->price_per_day;
        $total     = round($unitPrice * $days, 2);

        BookingVehicleRental::create([
            'booking_id'        => $booking->id,
            'vehicle_rental_id' => $vehicle->id,
            'days'              => $days,
            'unit_price'        => $unitPrice,
            'total_price'       => $total,
            'notes'             => $request->notes,
        ]);

        $this->syncBookingBill($booking);

        return redirect()->back()->with('success', "'{$vehicle->name}' rental added to booking.");
    }

    public function removeFromBooking(Booking $booking, BookingVehicleRental $vehicleRentalItem)
    {
        $vehicleRentalItem->delete();
        $this->syncBookingBill($booking);

        return redirect()->back()->with('success', 'Vehicle rental removed from booking.');
    }

    private function branchId(): ?int
    {
        return auth()->user()->branch_id ?? session('active_branch_id');
    }
}
