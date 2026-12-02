<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BookingAddon;
use App\Models\BookingAddonItem;
use App\Models\Booking;
use App\Services\TenantContext;
use App\Traits\SyncsBookingBill;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class BookingAddonController extends Controller
{
    use SyncsBookingBill;
    // ── Catalog management (Settings) ─────────────────────────────────────────

    public function index()
    {
        $addons = BookingAddon::orderBy('sort_order')->orderBy('name')->get();
        return view('admin.booking-addons.index', compact('addons'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:100',
            'price'      => 'required|numeric|min:0',
            'image'      => 'nullable|image|max:4096',
            'is_active'  => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $validated['branch_id']  = $this->branchId();
        $validated['is_active']  = $request->boolean('is_active', true);
        $validated['sort_order'] = $validated['sort_order'] ?? 0;

        if ($request->hasFile('image')) {
            $validated['image'] = $request->file('image')->store('booking-addons', 'public');
        }

        BookingAddon::create($validated);

        return redirect()->back()->with('success', 'Add-on item created.');
    }

    public function update(Request $request, BookingAddon $bookingAddon)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:100',
            'price'      => 'required|numeric|min:0',
            'image'      => 'nullable|image|max:4096',
            'is_active'  => 'nullable|boolean',
            'sort_order' => 'nullable|integer|min:0',
        ]);

        $validated['is_active'] = $request->boolean('is_active', true);

        if ($request->hasFile('image')) {
            if ($bookingAddon->image) {
                Storage::disk('public')->delete($bookingAddon->image);
            }
            $validated['image'] = $request->file('image')->store('booking-addons', 'public');
        }

        $bookingAddon->update($validated);

        return redirect()->back()->with('success', 'Add-on item updated.');
    }

    public function destroy(BookingAddon $bookingAddon)
    {
        if ($bookingAddon->image) {
            Storage::disk('public')->delete($bookingAddon->image);
        }
        $bookingAddon->delete();
        return redirect()->back()->with('success', 'Add-on item deleted.');
    }

    // ── Per-booking add / remove ───────────────────────────────────────────────

    public function addToBooking(Request $request, Booking $booking)
    {
        $branchConn = app(TenantContext::class)->getBranchConnection();
        $request->validate([
            'booking_addon_id' => "required|exists:{$branchConn}.booking_addons,id",
            'quantity'         => 'required|integer|min:1',
        ]);

        $addon     = BookingAddon::findOrFail($request->booking_addon_id);
        $qty       = (int) $request->quantity;
        $unitPrice = (float) $addon->price;
        $total     = round($unitPrice * $qty, 2);

        BookingAddonItem::create([
            'booking_id'       => $booking->id,
            'booking_addon_id' => $addon->id,
            'quantity'         => $qty,
            'unit_price'       => $unitPrice,
            'total_price'      => $total,
        ]);

        $this->syncBookingBill($booking);

        return redirect()->back()->with('success', "'{$addon->name}' added to booking.");
    }

    public function removeFromBooking(Booking $booking, BookingAddonItem $addonItem)
    {
        $addonItem->delete();
        $this->syncBookingBill($booking);

        return redirect()->back()->with('success', 'Add-on removed from booking.');
    }

    private function branchId(): ?int
    {
        return auth()->user()->branch_id ?? session('active_branch_id');
    }
}
