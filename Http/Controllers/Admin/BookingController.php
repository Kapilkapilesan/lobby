<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BookingRoomChange;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\HotelAccount;
use App\Models\Invoice;
use App\Models\Room;
use App\Services\SmsService;
use App\Traits\SyncsBookingBill;
use Illuminate\Http\Request;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BookingController extends Controller
{
    use SyncsBookingBill;
    public function index(Request $request)
    {
        $tab   = $request->get('tab', 'active');
        $query = Booking::with(['customer', 'room', 'branch']);

        if ($tab === 'checked_out') {
            $query->where('status', 'checked_out');
        } elseif ($tab === 'cancelled') {
            $query->where('status', 'cancelled');
        } else {
            $query->whereNotIn('status', ['checked_out', 'cancelled']);
            if ($request->status) {
                $query->where('status', $request->status);
            }
        }

        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->search) {
            $query->where(function ($q) use ($request) {
                $q->where('booking_number', 'like', "%{$request->search}%")
                  ->orWhereHas('customer', fn($q2) => $q2->where('first_name', 'like', "%{$request->search}%")
                      ->orWhere('last_name', 'like', "%{$request->search}%"));
            });
        }

        $bookings        = $query->latest()->paginate(15)->withQueryString();
        $branches        = Branch::where('status', 'active')->get();
        $checkedOutCount = Booking::where('status', 'checked_out')->count();
        $cancelledCount  = Booking::where('status', 'cancelled')->count();
        $activeCount     = Booking::whereNotIn('status', ['checked_out', 'cancelled'])->count();

        return view('admin.bookings.index', compact('bookings', 'branches', 'tab', 'checkedOutCount', 'cancelledCount', 'activeCount'));
    }

    public function create()
    {
        $branches  = Branch::where('status', 'active')->get();
        $customers = Customer::orderBy('first_name')->get();

        $customerData = $customers->mapWithKeys(fn($c) => [
            $c->id => [
                'name'             => $c->full_name,
                'phone'            => $c->phone,
                'email'            => $c->email,
                'photo_front_url'  => $c->id_photo_front ? \Storage::url($c->id_photo_front) : null,
                'photo_back_url'   => $c->id_photo_back  ? \Storage::url($c->id_photo_back)  : null,
                'photo_front_path' => $c->id_photo_front,
                'photo_back_path'  => $c->id_photo_back,
            ],
        ]);

        // Default times from the active branch
        $branchId = auth()->user()->branch_id ?? session('active_branch_id');
        $activeBranch = $branchId ? Branch::find($branchId) : null;
        $defaultCheckinTime  = $activeBranch?->default_checkin_time  ?? '14:00';
        $defaultCheckoutTime = $activeBranch?->default_checkout_time ?? '11:00';

        $company      = app()->bound('current_company') ? app('current_company') : null;
        $canAiPricing = $company && $company->hasFeature('ai_pricing');

        return view('admin.bookings.create', compact(
            'branches', 'customers', 'customerData',
            'defaultCheckinTime', 'defaultCheckoutTime',
            'canAiPricing'
        ));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'branch_id' => 'required|exists:branches,id',
            'customer_id' => ['required', Rule::exists($this->branchConn() . '.customers', 'id')],
            'room_id'     => ['required', Rule::exists($this->branchConn() . '.rooms', 'id')],
            'check_in_date' => 'required|date',
            'check_out_date' => 'nullable|date|after_or_equal:check_in_date',
            'adults' => 'required|integer|min:1',
            'children' => 'nullable|integer|min:0',
            'special_requests' => 'nullable|string',
            'discount_amount' => 'nullable|numeric|min:0',
            'extra_guest_charge' => 'nullable|numeric|min:0',
            'price_surcharge'    => 'nullable|numeric|min:0',
            'ac_enabled' => 'nullable|boolean',
            'checkin_time'  => 'nullable|date_format:H:i',
            'checkout_time' => 'nullable|date_format:H:i',
            'is_short_stay'    => 'nullable|boolean',
            'short_stay_hours' => 'nullable|integer|min:1|max:23',
        ]);

        $room = Room::findOrFail($validated['room_id']);

        // Check room availability before creating the booking.
        // For open-ended bookings (no checkout), use a far-future date so any
        // future reservation on this room is also treated as a conflict.
        $checkOutForConflict = $validated['check_out_date'] ?? '9999-12-31';
        $conflict = $room->conflictingBooking($validated['check_in_date'], $checkOutForConflict);
        if ($conflict) {
            // Soft block: an open-ended checked_in stay does not block a future reservation
            // (check-in strictly after today). Staff must check out the current guest before
            // the new guest arrives — but taking the reservation now is allowed.
            $softBlock = $conflict->check_out_date === null
                && $conflict->status === 'checked_in'
                && Carbon::parse($validated['check_in_date'])->gt(Carbon::today());

            if (!$softBlock) {
                if ($conflict->check_out_date === null) {
                    $msg = "Room {$room->room_number} has a guest currently checked in with no scheduled checkout (#{$conflict->booking_number}). Please check them out first.";
                } else {
                    $isOverstay = $conflict->status === 'checked_in'
                        && $conflict->check_out_date->lt(Carbon::today());
                    $msg = $isOverstay
                        ? "Room {$room->room_number} has an overstaying guest (#{$conflict->booking_number}, was due out {$conflict->check_out_date->format('d M Y')}). Their stay overlaps with the new booking dates. Ask the guest to check out or extend their stay first."
                        : "Room {$room->room_number} is already booked for those dates (#{$conflict->booking_number}, {$conflict->check_in_date->format('d M Y')} – {$conflict->check_out_date->format('d M Y')}).";
                }
                if ($request->expectsJson()) {
                    return response()->json(['error' => $msg], 422);
                }
                return back()->withInput()->withErrors(['room_id' => $msg]);
            }
            // Soft block — fall through and create the reservation
        }

        $isShortStay      = !empty($validated['is_short_stay']);
        $discountAmount   = $validated['discount_amount']   ?? 0;
        $extraGuestCharge = $validated['extra_guest_charge'] ?? 0;
        $priceSurcharge   = $validated['price_surcharge']   ?? 0;
        $acEnabled        = $request->boolean('ac_enabled');

        if ($isShortStay) {
            // Short stay: fixed package price, same-day checkout
            $shortStayHours = (int) ($validated['short_stay_hours'] ?? 1);
            $rates = $room->short_stay_rates ?? [];
            $pkg = collect($rates)->firstWhere('hours', $shortStayHours);
            $packagePrice = $pkg ? (float) $pkg['price'] : 0;
            $packageLabel = ($pkg['label'] ?? null) ?: "{$shortStayHours} Hours";

            $totalAmount = $packagePrice + $extraGuestCharge + $priceSurcharge;
            $finalAmount = max(0, $totalAmount - $discountAmount);

            // Force same-day checkout so it is never treated as open-ended
            $validated['check_out_date'] = $validated['check_in_date'];

            $roomChargeTotal = $packagePrice + $priceSurcharge;
            $invoiceItems = [
                ['description' => "Room {$room->room_number} — Short Stay ({$packageLabel})", 'amount' => $roomChargeTotal],
            ];
            if ($extraGuestCharge > 0) {
                $invoiceItems[] = ['description' => 'Extra guest charge', 'amount' => $extraGuestCharge];
            }
        } else {
            $openEnded = empty($validated['check_out_date']);
            $nights = $openEnded ? 0 : now()->parse($validated['check_in_date'])->diffInDays($validated['check_out_date']);

            $pricePerNight = (!$acEnabled && $room->hasAcPricing())
                ? $room->non_ac_price_per_night
                : $room->price_per_night;

            $roomTotal = round((float)$pricePerNight * $nights, 2);
            $acLabel = (!$acEnabled && $room->hasAcPricing()) ? ' (Non-AC)' : '';

            $totalGuests = ($validated['adults'] ?? 1) + ($validated['children'] ?? 0);
            $extraGuests = max(0, $totalGuests - $room->capacity);

            $totalAmount = $openEnded ? 0 : $roomTotal + $extraGuestCharge + $priceSurcharge;
            $finalAmount = $openEnded ? 0 : max(0, $totalAmount - $discountAmount);

            $roomChargeTotal = $roomTotal + $priceSurcharge;
            $invoiceItems = $openEnded
                ? [['description' => "Room {$room->room_number}{$acLabel} (open-ended — calculated at checkout)", 'amount' => 0]]
                : [['description' => "Room {$room->room_number}{$acLabel} ({$nights} nights)", 'amount' => $roomChargeTotal]];

            if (!$openEnded && $extraGuestCharge > 0) {
                $invoiceItems[] = ['description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests > 1 ? 's' : '') . ")", 'amount' => $extraGuestCharge];
            }
        }

        $booking = Booking::create([
            ...$validated,
            'children'          => $validated['children'] ?? 0,
            'ac_enabled'        => $acEnabled,
            'is_short_stay'     => $isShortStay,
            'short_stay_hours'  => $isShortStay ? ($validated['short_stay_hours'] ?? null) : null,
            'total_amount'      => $totalAmount,
            'discount_amount'   => $discountAmount,
            'extra_guest_charge'=> $extraGuestCharge,
            'price_surcharge'   => $priceSurcharge,
            'final_amount'      => $finalAmount,
            'status'            => $request->status === 'reserved' ? 'reserved' : 'confirmed',
            'payment_status'    => 'unpaid',
            'created_by'        => Auth::id(),
        ]);

        Invoice::create([
            'booking_id'      => $booking->id,
            'items'           => $invoiceItems,
            'subtotal'        => $totalAmount,
            'tax_amount'      => 0,
            'discount_amount' => $discountAmount,
            'total_amount'    => $finalAmount,
            'status'          => 'draft',
            'due_date'        => $booking->check_out_date ?? now()->addDays(1),
        ]);

        // SMS: booking confirmation
        $this->smsSend($booking, 'booking');

        if ($request->expectsJson()) {
            return response()->json(['success' => true, 'booking_id' => $booking->id]);
        }
        if ($request->input('redirect_to') === 'calendar') {
            return redirect()->route('admin.calendar.index')->with('success', 'Booking created successfully.');
        }
        return redirect()->route('admin.bookings.show', $booking)->with('success', 'Booking created successfully.');
    }

    public function storeGroup(Request $request)
    {
        $validated = $request->validate([
            'branch_id'                   => 'required|exists:branches,id',
            'customer_id'                 => ['required', Rule::exists($this->branchConn() . '.customers', 'id')],
            'group_name'                  => 'required|string|max:255',
            'rooms'                       => 'required|array|min:2',
            'rooms.*.room_id'             => ['required', Rule::exists($this->branchConn() . '.rooms', 'id')],
            'rooms.*.adults'              => 'required|integer|min:1',
            'rooms.*.children'            => 'nullable|integer|min:0',
            'rooms.*.check_in_date'       => 'required|date',
            'rooms.*.check_out_date'      => 'nullable|date',
            'rooms.*.checkin_time'        => 'nullable|date_format:H:i',
            'rooms.*.checkout_time'       => 'nullable|date_format:H:i',
            'rooms.*.discount_amount'     => 'nullable|numeric|min:0',
            'rooms.*.extra_guest_charge'  => 'nullable|numeric|min:0',
            'rooms.*.special_requests'    => 'nullable|string',
        ]);

        // Disallow duplicate rooms in the same group
        $roomIds = array_column($validated['rooms'], 'room_id');
        if (count($roomIds) !== count(array_unique($roomIds))) {
            return back()->withInput()->withErrors(['rooms' => 'Each room in a group booking must be unique.']);
        }

        // Pre-check availability for every room before creating anything
        $errors = [];
        foreach ($validated['rooms'] as $roomData) {
            $room                = Room::findOrFail($roomData['room_id']);
            $checkOutForConflict = $roomData['check_out_date'] ?? '9999-12-31';
            $conflict            = $room->conflictingBooking($roomData['check_in_date'], $checkOutForConflict);
            if ($conflict) {
                $softBlock = $conflict->check_out_date === null
                    && $conflict->status === 'checked_in'
                    && Carbon::parse($roomData['check_in_date'])->gt(Carbon::today());
                if (!$softBlock) {
                    $errors[] = "Room {$room->room_number}: " . (
                        $conflict->check_out_date === null
                            ? "has a guest currently checked in (#{$conflict->booking_number})."
                            : "already booked for those dates (#{$conflict->booking_number})."
                    );
                }
            }
        }
        if (!empty($errors)) {
            return back()->withInput()->withErrors(['rooms' => implode(' ', $errors)]);
        }

        $customer = \App\Models\Customer::findOrFail($validated['customer_id']);

        // Use earliest check-in and latest check-out across all rooms for the group record
        $allCheckIns  = array_column($validated['rooms'], 'check_in_date');
        $allCheckOuts = array_filter(array_column($validated['rooms'], 'check_out_date'));
        $groupCheckIn  = min($allCheckIns);
        $groupCheckOut = $allCheckOuts ? max($allCheckOuts) : $groupCheckIn;

        $groupBooking = \App\Models\GroupBooking::create([
            'group_name'          => $validated['group_name'],
            'contact_person'      => $customer->full_name,
            'contact_phone'       => $customer->phone ?? '',
            'contact_email'       => $customer->email ?? '',
            'branch_id'           => $validated['branch_id'],
            'check_in_date'       => $groupCheckIn,
            'check_out_date'      => $groupCheckOut,
            'total_rooms'         => count($validated['rooms']),
            'discount_percentage' => 0,
            'status'              => 'pending',
        ]);

        $bookings = [];
        foreach ($validated['rooms'] as $roomData) {
            $room      = Room::findOrFail($roomData['room_id']);
            $openEnded = empty($roomData['check_out_date']);
            $nights    = $openEnded ? 0 : Carbon::parse($roomData['check_in_date'])->diffInDays($roomData['check_out_date']);

            $discountAmount   = $roomData['discount_amount']    ?? 0;
            $extraGuestCharge = $roomData['extra_guest_charge'] ?? 0;
            $roomTotal        = round((float)$room->price_per_night * $nights, 2);
            $totalAmount      = $openEnded ? 0 : $roomTotal + $extraGuestCharge;
            $finalAmount      = $openEnded ? 0 : max(0, $totalAmount - $discountAmount);

            // Auto status: future check-in → reserved, today/past → confirmed
            $bookingStatus = Carbon::parse($roomData['check_in_date'])->gt(Carbon::today())
                ? 'reserved'
                : 'confirmed';

            $invoiceItems = $openEnded
                ? [['description' => "Room {$room->room_number} (open-ended — calculated at checkout)", 'amount' => 0]]
                : [['description' => "Room {$room->room_number} ({$nights} night" . ($nights != 1 ? 's' : '') . ")", 'amount' => $roomTotal]];

            if (!$openEnded && $extraGuestCharge > 0) {
                $extraGuests = max(0, ($roomData['adults'] + ($roomData['children'] ?? 0)) - $room->capacity);
                $invoiceItems[] = [
                    'description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests != 1 ? 's' : '') . ")",
                    'amount'      => $extraGuestCharge,
                ];
            }

            $booking = Booking::create([
                'branch_id'          => $validated['branch_id'],
                'customer_id'        => $validated['customer_id'],
                'room_id'            => $room->id,
                'check_in_date'      => $roomData['check_in_date'],
                'checkin_time'       => $roomData['checkin_time']  ?? null,
                'check_out_date'     => $roomData['check_out_date'] ?? null,
                'checkout_time'      => $roomData['checkout_time'] ?? null,
                'adults'             => $roomData['adults'],
                'children'           => $roomData['children'] ?? 0,
                'special_requests'   => $roomData['special_requests'] ?? null,
                'total_amount'       => $totalAmount,
                'discount_amount'    => $discountAmount,
                'extra_guest_charge' => $extraGuestCharge,
                'price_surcharge'    => 0,
                'final_amount'       => $finalAmount,
                'status'             => $bookingStatus,
                'payment_status'     => 'unpaid',
                'ac_enabled'         => true,
                'group_booking_id'   => $groupBooking->id,
                'created_by'         => Auth::id(),
            ]);

            Invoice::create([
                'booking_id'      => $booking->id,
                'items'           => $invoiceItems,
                'subtotal'        => $totalAmount,
                'tax_amount'      => 0,
                'discount_amount' => $discountAmount,
                'total_amount'    => $finalAmount,
                'status'          => 'draft',
                'due_date'        => $booking->check_out_date ?? now()->addDays(1),
            ]);

            $bookings[] = $booking;
        }

        if (!empty($bookings)) {
            $this->smsSend($bookings[0], 'booking');
        }

        $count = count($bookings);
        return redirect()->route('admin.bookings.index')
            ->with('success', "{$count} rooms booked successfully under group \"{$validated['group_name']}\".");
    }

    public function show(Booking $booking, Request $request)
    {
        // Sync the bill for any active booking so total_amount / final_amount always
        // reflect the current addons, products, vehicle rentals and room-service charges.
        // Skipped for checked-out / cancelled (totals are finalised) and open-ended
        // (total_amount is intentionally 0 until checkout for those).
        if (!in_array($booking->status, ['checked_out', 'cancelled']) && !$booking->isOpenEnded()) {
            $this->syncBookingBill($booking);
        }

        $booking->load(['customer', 'room.branch', 'branch', 'payments', 'invoice', 'roomServiceOrders', 'guests', 'addonItems.addon', 'bookingProducts.product', 'vehicleRentals.vehicle', 'roomChanges.fromRoom', 'roomChanges.toRoom', 'roomChanges.changedBy']);

        // Auto-refresh overstay charges whenever the booking page is viewed
        if (!$booking->isOpenEnded()
            && $booking->status === 'checked_in'
            && $booking->check_out_date
            && $booking->check_out_date->lt(Carbon::today())
        ) {
            $this->refreshOverstayCharges($booking);
        }

        $availableAddons = \App\Models\BookingAddon::where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->get();

        $availableProducts = \App\Models\Product::where('is_active', true)
            ->orderBy('sort_order')->orderBy('name')->get();

        $availableServices = \App\Models\RoomService::where('status', 'active')
            ->orderBy('category')->orderBy('name')->get();

        $bookingCompany       = app()->bound('current_company') ? app('current_company') : null;
        $canVehicleRental     = $bookingCompany && $bookingCompany->hasFeature('vehicle_rental');
        $availableVehicles    = $canVehicleRental
            ? \App\Models\VehicleRental::where('is_active', true)->orderBy('sort_order')->orderBy('name')->get()
            : collect();

        $availableRestaurants = ($bookingCompany && $bookingCompany->hasFeature('restaurant_menu'))
            ? \App\Models\Restaurant::where('status', 'active')
                ->with([
                    'items'  => fn($q) => $q->where('status', 'active')->with('category')->orderBy('name'),
                    'combos' => fn($q) => $q->where('status', 'active')->orderBy('name'),
                ])
                ->orderBy('name')
                ->get()
            : collect();

        // Branch-level defaults (from settings)
        $bookingBranch       = $booking->room?->branch ?? $booking->branch;
        $defaultCheckoutTime = $bookingBranch?->default_checkout_time ?? '11:00';
        $defaultCheckinTime  = $bookingBranch?->default_checkin_time  ?? '14:00';

        $roomServiceEnabled = (bool) ($booking->room?->branch?->room_service_enabled
            ?? $booking->branch?->room_service_enabled
            ?? false);

        $branchId = $booking->branch_id ?? auth()->user()?->branch_id ?? session('active_branch_id');
        $paymentMethods = \App\Models\BranchPaymentMethod::where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $chatOrders = \App\Models\RoomChatOrder::where('booking_id', $booking->id)
            ->latest()
            ->get();

        return view('admin.bookings.show', compact('booking', 'availableAddons', 'availableProducts', 'availableVehicles', 'canVehicleRental', 'availableServices', 'availableRestaurants', 'defaultCheckoutTime', 'defaultCheckinTime', 'bookingBranch', 'roomServiceEnabled', 'paymentMethods', 'chatOrders'));
    }

    public function edit(Booking $booking)
    {
        $branches = Branch::where('status', 'active')->get();
        $customers = Customer::orderBy('first_name')->get();
        $rooms = Room::with('branch')->get();
        return view('admin.bookings.edit', compact('booking', 'branches', 'customers', 'rooms'));
    }

    public function update(Request $request, Booking $booking)
    {
        $validated = $request->validate([
            'status' => 'required|in:reserved,pending,confirmed,checked_in,checked_out,cancelled,no_show',
            'payment_status' => 'required|in:unpaid,partial,paid,refunded',
            'special_requests' => 'nullable|string',
            'discount_amount' => 'nullable|numeric|min:0',
        ]);

        $booking->update($validated);
        return redirect()->route('admin.bookings.show', $booking)->with('success', 'Booking updated successfully.');
    }

    public function updateDates(Request $request, Booking $booking)
    {
        if (!in_array($booking->status, ['reserved', 'confirmed'])) {
            return back()->with('error', 'Dates can only be modified for reserved or confirmed bookings.');
        }

        // Normalize time fields: strip seconds if present (browsers may submit H:i:s)
        foreach (['checkin_time', 'checkout_time'] as $field) {
            if ($request->filled($field)) {
                $request->merge([$field => substr($request->input($field), 0, 5)]);
            }
        }

        $validated = $request->validate([
            'check_in_date'  => 'required|date',
            'check_out_date' => 'nullable|date|after_or_equal:check_in_date',
            'checkin_time'   => 'nullable|date_format:H:i',
            'checkout_time'  => 'nullable|date_format:H:i',
        ]);

        // Ensure no other booking conflicts with the new dates (excluding self)
        $conflict = $booking->room->conflictingBooking(
            $validated['check_in_date'],
            $validated['check_out_date'] ?? null,
            $booking->id
        );
        if ($conflict) {
            return back()->with('error', "Room is already booked for those dates (#{$conflict->booking_number}).");
        }

        $room      = $booking->room;
        $openEnded = empty($validated['check_out_date']);
        $nights    = $openEnded ? 0 : Carbon::parse($validated['check_in_date'])->diffInDays($validated['check_out_date']);

        $acEnabled     = $booking->ac_enabled ?? true;
        $pricePerNight = (!$acEnabled && $room->hasAcPricing()) ? $room->non_ac_price_per_night : $room->price_per_night;
        $acLabel       = (!$acEnabled && $room->hasAcPricing()) ? ' (Non-AC)' : '';

        $roomTotal    = $openEnded ? 0 : round((float)$pricePerNight * $nights, 2);
        $totalAmount  = $openEnded ? 0 : $roomTotal + ($booking->extra_guest_charge ?? 0) + ($booking->price_surcharge ?? 0);
        $finalAmount  = $openEnded ? 0 : max(0, $totalAmount - ($booking->discount_amount ?? 0));

        $booking->update([
            'check_in_date'  => $validated['check_in_date'],
            'check_out_date' => $validated['check_out_date'] ?? null,
            'checkin_time'   => $validated['checkin_time']   ?? $booking->checkin_time,
            'checkout_time'  => $validated['checkout_time']  ?? $booking->checkout_time,
            'total_amount'   => $totalAmount,
            'final_amount'   => $finalAmount,
        ]);

        if ($booking->invoice) {
            $invoiceItems = $openEnded
                ? [['description' => "Room {$room->room_number}{$acLabel} (open-ended — calculated at checkout)", 'amount' => 0]]
                : [['description' => "Room {$room->room_number}{$acLabel} ({$nights} night" . ($nights != 1 ? 's' : '') . ")", 'amount' => $roomTotal + ($booking->price_surcharge ?? 0)]];

            if (!$openEnded && ($booking->extra_guest_charge ?? 0) > 0) {
                $extraGuests = max(0, ($booking->adults + $booking->children) - $room->capacity);
                $invoiceItems[] = ['description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests != 1 ? 's' : '') . ")", 'amount' => $booking->extra_guest_charge];
            }

            $booking->invoice->update([
                'items'        => $invoiceItems,
                'subtotal'     => $totalAmount,
                'total_amount' => $finalAmount,
                'due_date'     => $validated['check_out_date'] ?? now()->addDays(1),
            ]);
        }

        return redirect()->route('admin.bookings.show', $booking)->with('success', 'Reservation dates updated.');
    }

    public function extendCheckout(Request $request, Booking $booking)
    {
        if ($booking->status !== 'checked_in') {
            return back()->with('error', 'Stay can only be extended for checked-in bookings.');
        }
        if ($booking->isOpenEnded()) {
            return back()->with('error', 'Open-ended stays do not have a fixed checkout date to extend.');
        }
        if ($booking->is_short_stay) {
            return back()->with('error', 'Short-stay packages cannot be extended this way.');
        }

        $isFree = (bool) $request->input('is_free', false);

        $currentCheckout = $booking->check_out_date;

        $requestedDate = $request->input('new_check_out_date');
        if ($requestedDate && Carbon::parse($requestedDate)->gt($currentCheckout)) {
            $newCheckout = Carbon::parse($requestedDate)->startOfDay();
        } else {
            $newCheckout = $currentCheckout->copy()->addDay();
        }

        $extraNights = max(1, (int) $currentCheckout->diffInDays($newCheckout));

        // Ensure no other booking conflicts with the extended dates
        $conflict = $booking->room->conflictingBooking(
            $booking->check_in_date->toDateString(),
            $newCheckout->toDateString(),
            $booking->id
        );
        if ($conflict) {
            return back()->with('error', "Room is already booked for those dates (#{$conflict->booking_number}).");
        }

        $room          = $booking->room;
        $acEnabled     = $booking->ac_enabled ?? true;
        $pricePerNight = (!$acEnabled && $room->hasAcPricing())
            ? $room->non_ac_price_per_night
            : $room->price_per_night;
        $acLabel = (!$acEnabled && $room->hasAcPricing()) ? ' (Non-AC)' : '';

        $booking->check_out_date = $newCheckout->toDateString();

        if (!$isFree) {
            $extraCost = round((float) $pricePerNight * $extraNights, 2);
            $newTotal  = $booking->total_amount + $extraCost;
            $newFinal  = max(0, $newTotal - ($booking->discount_amount ?? 0));
            $booking->total_amount  = $newTotal;
            $booking->final_amount  = $newFinal;
            $booking->payment_status = $booking->payment_status === 'paid' ? 'partial' : $booking->payment_status;
        }

        $booking->save();

        if ($booking->invoice) {
            $items = $booking->invoice->items ?? [];
            $nightLabel = $extraNights === 1 ? 'extra night' : "{$extraNights} extra nights";
            if ($isFree) {
                $items[] = ['description' => "Extended stay — {$nightLabel} until " . $newCheckout->format('M d, Y') . " (complimentary)", 'amount' => 0];
            } else {
                $items[] = ['description' => "Extended stay — {$nightLabel} {$room->room_number}{$acLabel} until " . $newCheckout->format('M d, Y'), 'amount' => $extraCost];
            }
            $booking->invoice->update([
                'items'        => $items,
                'subtotal'     => $booking->total_amount,
                'total_amount' => $booking->final_amount,
                'due_date'     => $newCheckout->toDateString(),
            ]);
        }

        $nightLabel = $extraNights === 1 ? '1 extra night' : "{$extraNights} extra nights";
        $msg = "Checkout extended to " . $newCheckout->format('M d, Y') . " ({$nightLabel}).";
        if ($isFree) {
            $msg .= " Extension is complimentary — no charge added.";
        } else {
            $msg .= " Charge of " . number_format($extraCost, 2) . " added to the bill.";
        }

        return redirect()->route('admin.bookings.show', $booking)->with('success', $msg);
    }

    public function applyDiscount(Request $request, Booking $booking)
    {
        $request->validate([
            'discount_type'   => 'required|in:fixed,percentage',
            'discount_amount' => 'required|numeric|min:0.01',
        ]);

        // For open-ended stays total_amount is 0 until checkout — sum all current charges as base
        $base = $booking->isOpenEnded()
            ? $booking->openEndedCurrentCost()
                + (float) $booking->addonItems->sum('total_price')
                + (float) $booking->bookingProducts->sum('total_selling')
                + (float) $booking->vehicleRentals->sum('total_price')
                + (float) $booking->roomServiceOrders->whereNotIn('status', ['cancelled'])->sum('total_amount')
                + (float) $booking->chatOrders->where('order_type', 'custom')->where('status', 'confirmed')->where('total_amount', '>', 0)->sum('total_amount')
            : (float) $booking->total_amount;

        if ($request->discount_type === 'percentage') {
            if ($request->discount_amount > 100) {
                return back()->withErrors(['discount_amount' => 'Percentage discount cannot exceed 100%.'])->withInput();
            }
            $discountValue = round($base * $request->discount_amount / 100, 2);
        } else {
            $discountValue = (float) $request->discount_amount;
        }

        if ($discountValue >= $base) {
            return back()->withErrors(['discount_amount' => 'Discount cannot be equal to or greater than the bill amount (' . number_format($base, 2) . ').'])->withInput();
        }

        // Replace (set) the discount, not accumulate
        $newDiscount = round($discountValue, 2);
        $newFinal    = max(0, round($base - $newDiscount, 2));

        // For open-ended stays, store discount_amount but leave total_amount/final_amount
        // at 0 — the actual final is recalculated at checkout using the stored discount
        if ($booking->isOpenEnded()) {
            $booking->update(['discount_amount' => $newDiscount]);
        } else {
            $booking->update([
                'discount_amount' => $newDiscount,
                'final_amount'    => $newFinal,
            ]);
        }

        if ($booking->invoice) {
            $booking->invoice->update([
                'discount_amount' => $newDiscount,
                'total_amount'    => $newFinal,
            ]);
        }

        $wasExisting = ($booking->getOriginal('discount_amount') ?? 0) > 0;
        return back()->with('success', $wasExisting ? 'Discount updated successfully.' : 'Discount applied successfully.');
    }

    public function confirmReservation(Booking $booking)
    {
        if ($booking->status !== 'reserved') {
            return back()->with('error', 'Only reserved bookings can be confirmed.');
        }
        $booking->update(['status' => 'confirmed']);
        return redirect()->route('admin.bookings.show', $booking)->with('success', 'Reservation confirmed.');
    }

    /**
     * Check whether today differs from the booked check-in date and whether the room is available.
     * Returns JSON consumed by the check-in modal JS.
     */
    public function earlyCheckInCheck(Booking $booking)
    {
        $today          = Carbon::today()->toDateString();
        $bookedCheckIn  = $booking->check_in_date?->toDateString();
        $bookedCheckOut = $booking->check_out_date?->toDateString();

        if ($today === $bookedCheckIn) {
            return response()->json(['date_mismatch' => false]);
        }

        $room     = $booking->room;
        $conflict = $room->conflictingBooking($today, $bookedCheckOut, $booking->id);

        // Only treat the room as physically blocked when someone is actually checked_in.
        // Reserved/confirmed bookings haven't arrived yet — don't block a physical arrival.
        $available = $conflict === null || $conflict->status !== 'checked_in';

        $similarRooms = [];
        if (!$available) {
            // Find rooms that have no checked_in guest for this period
            $candidates = Room::whereNotIn('status', ['maintenance'])
                ->where('id', '!=', $room->id)
                ->orderByRaw("CASE WHEN room_type = ? THEN 0 ELSE 1 END", [$room->room_type])
                ->get();

            foreach ($candidates as $r) {
                $c = $r->conflictingBooking($today, $bookedCheckOut);
                if (!$c || $c->status !== 'checked_in') {
                    $similarRooms[] = [
                        'id'             => $r->id,
                        'room_number'    => $r->room_number,
                        'room_type'      => ucfirst(str_replace('_', ' ', $r->room_type)),
                        'price_per_night'=> (float) $r->price_per_night,
                        'capacity'       => $r->capacity,
                        'same_type'      => $r->room_type === $room->room_type,
                    ];
                    if (count($similarRooms) >= 5) break;
                }
            }
        }

        return response()->json([
            'date_mismatch'              => true,
            'today'                      => $today,
            'today_formatted'            => Carbon::today()->format('M d, Y'),
            'original_checkin'           => $bookedCheckIn,
            'original_checkin_formatted' => $booking->check_in_date->format('M d, Y'),
            'checkout_date'              => $bookedCheckOut,
            'checkout_formatted'         => $booking->check_out_date?->format('M d, Y') ?? 'Open-ended',
            'room_available'             => $available,
            'similar_rooms'              => $similarRooms,
        ]);
    }

    public function checkIn(Request $request, Booking $booking)
    {
        if (!in_array($booking->status, ['confirmed', 'reserved'])) {
            return back()->with('error', 'Booking must be confirmed before check-in.');
        }

        $newCheckIn  = $request->input('new_check_in_date');
        $newCheckOut = $request->input('new_check_out_date');
        $newRoomId   = $request->input('new_room_id');

        // Always verify the room is not already occupied before proceeding.
        // Use the adjusted dates/room if provided, otherwise use the booking's own values.
        $roomToCheck  = ($newRoomId && $newRoomId != $booking->room_id) ? Room::findOrFail($newRoomId) : $booking->room;
        $checkInDate  = $newCheckIn  ?: $booking->check_in_date->toDateString();
        $checkOutDate = $newCheckOut ?: $booking->check_out_date?->toDateString();
        $excludeId    = ($newRoomId && $newRoomId != $booking->room_id) ? null : $booking->id;

        $conflict = $roomToCheck->conflictingBooking($checkInDate, $checkOutDate, $excludeId);
        if ($conflict && $conflict->status === 'checked_in') {
            return back()->with('error', "Room {$roomToCheck->room_number} is currently occupied by another guest (#{$conflict->booking_number}).");
        }

        if ($newCheckIn) {
            // Recalculate amounts for date/room change at check-in
            $room          = $roomToCheck;
            $openEnded     = empty($newCheckOut);
            $nights        = $openEnded ? 0 : Carbon::parse($newCheckIn)->diffInDays($newCheckOut);
            $acEnabled     = $booking->ac_enabled ?? true;
            $pricePerNight = (!$acEnabled && $room->hasAcPricing())
                ? $room->non_ac_price_per_night
                : $room->price_per_night;
            $roomTotal     = $openEnded ? 0 : round((float)$pricePerNight * $nights, 2);
            $totalAmount   = $openEnded ? 0 : $roomTotal + ($booking->extra_guest_charge ?? 0);
            $finalAmount   = $openEnded ? 0 : max(0, $totalAmount - ($booking->discount_amount ?? 0));

            $updateData = [
                'check_in_date'  => $newCheckIn,
                'check_out_date' => $newCheckOut ?: null,
                'total_amount'   => $totalAmount,
                'final_amount'   => $finalAmount,
            ];
            if ($newRoomId && $newRoomId != $booking->room_id) {
                $updateData['room_id'] = $newRoomId;
            }
            $booking->fill($updateData)->save();
        }

        try {
            $booking->checkIn();
        } catch (\RuntimeException $e) {
            return back()->with('error', $e->getMessage());
        }

        // SMS: check-in confirmation
        $this->smsSend($booking->fresh(), 'checkin');

        return redirect()->route('admin.bookings.show', $booking)->with('success', 'Guest checked in successfully.');
    }

    public function checkOut(Request $request, Booking $booking)
    {
        if ($booking->status !== 'checked_in') {
            return back()->with('error', 'Booking must be checked-in before check-out.');
        }

        $lateCheckoutFee     = (float) ($request->input('late_checkout_fee', 0));
        $earlyCheckoutDiscount = (float) ($request->input('early_checkout_discount', 0));

        // Overstaying bookings already have their extra nights in refreshOverstayCharges().
        // Accepting a late_checkout_fee on top would double-charge the guest.
        $isBookingOverstay = !$booking->isOpenEnded()
            && $booking->check_out_date
            && $booking->check_out_date->copy()->startOfDay()->lt(Carbon::today());
        if ($isBookingOverstay) {
            $lateCheckoutFee = 0;
        }

        $room      = $booking->room;
        $acEnabled = $booking->ac_enabled ?? true;
        $pricePerNight = (!$acEnabled && $room->hasAcPricing())
            ? $room->non_ac_price_per_night
            : $room->price_per_night;
        $acLabel = (!$acEnabled && $room->hasAcPricing()) ? ' (Non-AC)' : '';

        // Recalculate for open-ended (no checkout date) bookings
        $wasOpenEnded = $booking->isOpenEnded();
        if ($wasOpenEnded) {
            $now = Carbon::now();

            // Night count is calendar-day based. If the room was changed mid-stay, count
            // only the nights in the current room (from room_change_date); the carried charge
            // covers the previous room(s).
            $effectiveCheckInDay = $booking->room_change_date
                ? Carbon::parse($booking->room_change_date)->startOfDay()
                : Carbon::parse($booking->check_in_date)->startOfDay();
            $checkOutDay = $now->copy()->startOfDay();
            $nights      = max(1, $effectiveCheckInDay->diffInDays($checkOutDay));

            $carriedCharge    = (float) ($booking->room_change_carried_charge ?? 0);
            $roomTotal        = $carriedCharge + round((float)$pricePerNight * $nights, 2);
            $extraGuestCharge = $booking->extra_guest_charge ?? 0;

            $booking->loadMissing(['addonItems', 'bookingProducts', 'vehicleRentals', 'roomServiceOrders', 'chatOrders']);
            $addonTotal         = (float) $booking->addonItems->sum('total_price');
            $productTotal       = (float) $booking->bookingProducts->sum('total_selling');
            $vehicleRentalTotal = (float) $booking->vehicleRentals->sum('total_price');
            $roomServiceTotal   = (float) $booking->roomServiceOrders->whereNotIn('status', ['cancelled'])->sum('total_amount');
            $customRequestTotal = (float) $booking->chatOrders->where('order_type', 'custom')->where('status', 'confirmed')->where('total_amount', '>', 0)->sum('total_amount');

            $totalAmount = $roomTotal + $extraGuestCharge + $addonTotal + $productTotal + $vehicleRentalTotal + $roomServiceTotal + $customRequestTotal + $lateCheckoutFee;
            $finalAmount = max(0, $totalAmount - ($booking->discount_amount ?? 0));

            $booking->check_out_date  = $now->toDateString();
            $booking->checkout_time   = $now->format('H:i');
            $booking->total_amount    = $totalAmount;
            $booking->final_amount    = $finalAmount;
            $booking->payment_status  = 'unpaid';
            $booking->save();

            // Update invoice with actual stay details
            if ($booking->invoice) {
                $extraGuests = max(0, ($booking->adults + $booking->children) - $room->capacity);
                $newRoomCharge = round((float)$pricePerNight * $nights, 2);
                $items = [];

                // If the room was changed mid-stay, the carried charge is already broken down
                // in the invoice from changeRoom. Re-emit those items here at checkout.
                if ($carriedCharge > 0) {
                    foreach ($booking->roomChanges as $change) {
                        // Each prior room's line was already described; carry them verbatim
                        // by pulling from the existing invoice items that aren't "calculated at checkout".
                        break; // just use a single carried-charge summary line
                    }
                    $items[] = ['description' => 'Previous room charges (carried forward)', 'amount' => $carriedCharge];
                }

                $items[] = ['description' => "Room {$room->room_number}{$acLabel} ({$nights} night" . ($nights > 1 ? 's' : '') . " — calculated at checkout)", 'amount' => $newRoomCharge];

                if ($extraGuestCharge > 0) {
                    $items[] = ['description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests > 1 ? 's' : '') . ")", 'amount' => $extraGuestCharge];
                }
                if ($lateCheckoutFee > 0) {
                    $items[] = ['description' => 'Late checkout fee', 'amount' => $lateCheckoutFee];
                }
                $booking->invoice->update([
                    'items'        => $items,
                    'subtotal'     => $totalAmount,
                    'total_amount' => $finalAmount,
                    'due_date'     => $now->toDateString(),
                    'status'       => 'sent',
                ]);
            }
        } else {
            // Fixed-stay booking
            $today          = Carbon::today();
            $isEarlyCheckout = !$booking->is_short_stay
                && $booking->check_out_date
                && $booking->check_out_date->copy()->startOfDay()->gt($today);

            if ($isEarlyCheckout) {
                // Guest is leaving before the scheduled checkout date.
                // If the room was changed mid-stay, count only the nights in the current room;
                // the carried charge covers previous rooms.
                $carriedCharge    = (float) ($booking->room_change_carried_charge ?? 0);
                $effectiveCheckIn = $booking->room_change_date
                    ? Carbon::parse($booking->room_change_date)->startOfDay()
                    : Carbon::parse($booking->check_in_date)->startOfDay();
                $actualNights = max(1, (int) $effectiveCheckIn->diffInDays($today));

                $newRoomCharge    = round((float)$pricePerNight * $actualNights, 2);
                $extraGuestCharge = $booking->extra_guest_charge ?? 0;
                $priceSurcharge   = $booking->price_surcharge    ?? 0;

                $booking->loadMissing(['addonItems', 'bookingProducts', 'vehicleRentals', 'roomServiceOrders', 'chatOrders']);
                $addonTotal         = (float) $booking->addonItems->sum('total_price');
                $productTotal       = (float) $booking->bookingProducts->sum('total_selling');
                $vehicleRentalTotal = (float) $booking->vehicleRentals->sum('total_price');
                $roomServiceTotal   = (float) $booking->roomServiceOrders->whereNotIn('status', ['cancelled'])->sum('total_amount');
                $customRequestTotal = (float) $booking->chatOrders->where('order_type', 'custom')->where('status', 'confirmed')->where('total_amount', '>', 0)->sum('total_amount');

                $newTotal = $carriedCharge + $newRoomCharge + $priceSurcharge + $extraGuestCharge + $addonTotal + $productTotal + $vehicleRentalTotal + $roomServiceTotal + $customRequestTotal + $lateCheckoutFee;
                $newFinal = max(0, $newTotal - ($booking->discount_amount ?? 0) - $earlyCheckoutDiscount);

                $booking->check_out_date  = $today->toDateString();
                $booking->checkout_time   = now()->format('H:i');
                $booking->total_amount    = $newTotal;
                $booking->final_amount    = $newFinal;
                $booking->payment_status  = 'unpaid';
                $booking->save();

                if ($booking->invoice) {
                    $extraGuests = max(0, ($booking->adults + $booking->children) - $room->capacity);
                    $items = [];
                    if ($carriedCharge > 0) {
                        $items[] = ['description' => 'Previous room charges (carried forward)', 'amount' => $carriedCharge];
                    }
                    $items[] = ['description' => "Room {$room->room_number}{$acLabel} ({$actualNights} night" . ($actualNights > 1 ? 's' : '') . " — early checkout)", 'amount' => $newRoomCharge + $priceSurcharge];
                    if ($extraGuestCharge > 0) {
                        $items[] = ['description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests > 1 ? 's' : '') . ")", 'amount' => $extraGuestCharge];
                    }
                    if ($earlyCheckoutDiscount > 0) {
                        $items[] = ['description' => 'Early checkout discount', 'amount' => -$earlyCheckoutDiscount];
                    }
                    if ($lateCheckoutFee > 0) {
                        $items[] = ['description' => 'Late checkout fee', 'amount' => $lateCheckoutFee];
                    }
                    $booking->invoice->update([
                        'items'           => $items,
                        'subtotal'        => $newTotal,
                        'discount_amount' => ($booking->discount_amount ?? 0) + $earlyCheckoutDiscount,
                        'total_amount'    => $newFinal,
                        'due_date'        => $today->toDateString(),
                        'status'          => 'sent',
                    ]);
                }
            } elseif ($lateCheckoutFee > 0) {
                // Normal or late fixed-stay: add late fee on top
                $newTotal  = $booking->total_amount + $lateCheckoutFee;
                $newFinal  = max(0, $newTotal - ($booking->discount_amount ?? 0));
                $booking->total_amount   = $newTotal;
                $booking->final_amount   = $newFinal;
                $booking->payment_status = 'unpaid';
                $booking->save();

                if ($booking->invoice) {
                    $items   = $booking->invoice->items ?? [];
                    $items[] = ['description' => 'Late checkout fee', 'amount' => $lateCheckoutFee];
                    $booking->invoice->update([
                        'items'        => $items,
                        'subtotal'     => $newTotal,
                        'total_amount' => $newFinal,
                        'status'       => 'sent',
                    ]);
                }
            }
        }

        $booking->checkOut();

        // SMS: check-out confirmation
        $this->smsSend($booking->fresh(), 'checkout');

        $msg = 'Guest checked out successfully.';
        if ($wasOpenEnded) {
            $msg = "Guest checked out. Stay calculated at {$booking->nights} night(s). Payment of {$booking->final_amount} is due.";
        } elseif (isset($isEarlyCheckout) && $isEarlyCheckout) {
            $msg = "Guest checked out early. Bill revised to {$actualNights} night(s).";
            if ($earlyCheckoutDiscount > 0) {
                $msg .= " Early checkout discount of {$earlyCheckoutDiscount} applied.";
            }
        }
        if ($lateCheckoutFee > 0) {
            $msg .= " Late checkout fee of {$lateCheckoutFee} applied.";
        }
        return redirect()->route('admin.bookings.show', $booking)->with('success', $msg);
    }

    public function cancel(Booking $booking)
    {
        if (in_array($booking->status, ['checked_in', 'checked_out'])) {
            return back()->with('error', 'Cannot cancel an active or completed booking.');
        }
        $booking->update(['status' => 'cancelled']);
        if ($booking->room->status === 'occupied') {
            $booking->room->update(['status' => 'available']);
        }
        return redirect()->route('admin.bookings.show', $booking)->with('success', 'Booking cancelled.');
    }

    public function cancelAfterCheckin(Request $request, Booking $booking)
    {
        if ($booking->status !== 'checked_in') {
            return back()->with('error', 'This action is only available for checked-in bookings.');
        }

        $branch = \App\Models\Branch::find($booking->branch_id);
        $windowMinutes = (int) ($branch->post_checkin_cancel_window_minutes ?? 30);

        if ($windowMinutes > 0 && $booking->actual_check_in) {
            $minutesSinceCheckin = $booking->actual_check_in->diffInMinutes(now());
            if ($minutesSinceCheckin > $windowMinutes) {
                return back()->with('error',
                    "Cannot cancel: the {$windowMinutes}-minute cancellation window has expired. Guest checked in {$minutesSinceCheckin} minutes ago."
                );
            }
        }

        // Compute total eligible to refund server-side so the client can't spoof it
        $eligiblePayments = $booking->payments()
            ->whereNotIn('status', ['refunded', 'failed'])
            ->where('payment_type', '!=', 'refund')
            ->get();

        $totalPaid = $eligiblePayments->sum('amount');

        // Determine which refund methods are valid for this booking
        $guestMethods  = $eligiblePayments->pluck('payment_method')->unique()->values()->toArray();
        $paidByCardOnly = in_array('card', $guestMethods) && count($guestMethods) === 1;

        if ($paidByCardOnly) {
            $allowedRefundMethods = ['card'];
        } else {
            // Cash or bank transfer payment — bank transfer always allowed,
            // cash only if staff has undeposited cash on hand
            $allowedRefundMethods = ['bank_transfer'];
            $hasPendingCash = \App\Models\Payment::where('payment_method', 'cash')
                ->whereNull('cash_deposit_id')
                ->where('status', 'pending')
                ->where('payment_type', '!=', 'refund')
                ->where('processed_by', Auth::id())
                ->exists();
            if ($hasPendingCash) {
                $allowedRefundMethods[] = 'cash';
            }
        }

        $allowedMethodsStr = implode(',', $allowedRefundMethods);

        $request->validate([
            'cancel_reason'         => 'required|string|max:1000',
            'refund_amount'         => "required|numeric|min:0|max:{$totalPaid}",
            'refund_payment_method' => "required|in:{$allowedMethodsStr}",
            'deduction_amount'      => 'nullable|numeric|min:0',
            'deduction_note'        => 'nullable|string|max:500',
        ]);

        DB::transaction(function () use ($booking, $request, $eligiblePayments, $totalPaid) {
            $reason          = $request->input('cancel_reason');
            $refundAmount    = (float) $request->input('refund_amount');
            $refundMethod    = $request->input('refund_payment_method');
            $deductionAmt    = (float) ($request->input('deduction_amount') ?? 0);
            $deductionNote   = $request->input('deduction_note');

            // Mark all original payments as refunded
            foreach ($eligiblePayments as $payment) {
                $payment->update(['status' => 'refunded']);
            }

            // Build notes
            $refundNotes = "Refund — {$reason}";
            if ($deductionAmt > 0) {
                $refundNotes .= ". Deduction: {$deductionAmt}";
                if ($deductionNote) $refundNotes .= " ({$deductionNote})";
            }

            // Create a pending refund payment — requires manager confirmation in Hotel Money
            $refundPayment = null;
            if ($refundAmount > 0) {
                $refundPayment = \App\Models\Payment::create([
                    'booking_id'     => $booking->id,
                    'customer_id'    => $booking->customer_id,
                    'payment_type'   => 'refund',
                    'amount'         => $refundAmount,
                    'payment_method' => $refundMethod,
                    'status'         => 'pending',   // pending until manager confirms
                    'notes'          => $refundNotes,
                    'processed_by'   => Auth::id(),
                ]);

                // Record as pending debit in Hotel Money — manager must confirm
                $hotelAccount = HotelAccount::where('branch_id', $booking->branch_id)->first();
                $hotelAccount?->recordPendingRefund(
                    $refundAmount,
                    "Refund {$booking->booking_number}" . ($deductionAmt > 0 ? " (after {$deductionAmt} deduction)" : ''),
                    $booking->id,
                    Auth::id(),
                    $refundPayment->id
                );
            }

            $booking->update([
                'status'           => 'cancelled',
                'payment_status'   => $refundAmount >= $totalPaid ? 'refunded' : 'partial',
                'actual_check_out' => now(),
                'cancel_reason'    => $reason,
            ]);

            $booking->room->update(['status' => 'available']);
        });

        return redirect()->route('admin.bookings.show', $booking)
            ->with('success', 'Booking cancelled. Refund request sent to Hotel Money for manager confirmation.');
    }

    /**
     * Return rooms available for the booking's date range so staff can pick
     * a replacement. Excludes the currently assigned room.
     */
    public function availableRoomsForChange(Booking $booking)
    {
        $checkIn  = $booking->check_in_date->format('Y-m-d');
        $checkOut = $booking->check_out_date?->format('Y-m-d');

        $rooms = Room::where('branch_id', $booking->branch_id)
            ->where('id', '!=', $booking->room_id)
            ->whereNotIn('status', ['maintenance'])
            ->get()
            ->filter(function (Room $room) use ($booking, $checkIn, $checkOut) {
                // For checked_in bookings, only block the new room if another
                // guest is physically checked in — reserved/confirmed don't count.
                $conflict = $room->conflictingBooking($checkIn, $checkOut, null);
                if (!$conflict) return true;
                if ($booking->status === 'checked_in' && $conflict->status !== 'checked_in') return true;
                return false;
            })
            ->values()
            ->map(fn(Room $r) => [
                'id'             => $r->id,
                'room_number'    => $r->room_number,
                'room_type'      => $r->room_type,
                'floor'          => $r->floor,
                'capacity'       => $r->capacity,
                'price_per_night'=> (float) $r->price_per_night,
                'status'         => $r->status,
                'same_type'      => $r->room_type === $booking->room->room_type,
            ]);

        return response()->json(['rooms' => $rooms]);
    }

    /**
     * Change the room assigned to a booking (before or after check-in).
     */
    public function changeRoom(Request $request, Booking $booking)
    {
        if (!in_array($booking->status, ['reserved', 'confirmed', 'checked_in'])) {
            return back()->with('error', 'Room can only be changed for reserved, confirmed, or checked-in bookings.');
        }

        $request->validate([
            'new_room_id' => ['required', 'integer', Rule::exists($this->branchConn() . '.rooms', 'id')],
            'reason'      => 'nullable|string|max:500',
        ]);

        $newRoom = Room::findOrFail($request->new_room_id);
        $oldRoom = $booking->room;

        if ($newRoom->id === $oldRoom->id) {
            return back()->with('error', 'The selected room is the same as the current room.');
        }

        // Availability check
        $conflict = $newRoom->conflictingBooking(
            $booking->check_in_date->format('Y-m-d'),
            $booking->check_out_date?->format('Y-m-d'),
            null
        );
        if ($conflict) {
            // For checked_in bookings only hard-block when the conflict is also checked_in.
            if ($booking->status !== 'checked_in' || $conflict->status === 'checked_in') {
                return back()->with('error', "Room {$newRoom->room_number} is not available — conflicts with booking #{$conflict->booking_number}.");
            }
        }

        DB::transaction(function () use ($booking, $newRoom, $oldRoom, $request) {
            $today     = Carbon::today();
            $changeDate = $today->toDateString();

            // ── Carry forward charges already accrued in the old room ──────────
            // effective_start = when the current room assignment began
            $effectiveStart = $booking->room_change_date ?? $booking->check_in_date;
            $nightsInOldRoom = max(0, Carbon::parse($effectiveStart)->startOfDay()->diffInDays($today));

            $acEnabled        = $booking->ac_enabled ?? true;
            $oldPricePerNight = (!$acEnabled && $oldRoom->hasAcPricing())
                ? (float) $oldRoom->non_ac_price_per_night
                : (float) $oldRoom->price_per_night;
            $oldAcLabel = (!$acEnabled && $oldRoom->hasAcPricing()) ? ' (Non-AC)' : '';

            $oldRoomCharge  = $nightsInOldRoom * $oldPricePerNight;
            $carriedCharge  = (float) ($booking->room_change_carried_charge ?? 0) + $oldRoomCharge;

            // ── New room pricing ─────────────────────────────────────────────────
            $newPricePerNight = (!$acEnabled && $newRoom->hasAcPricing())
                ? (float) $newRoom->non_ac_price_per_night
                : (float) $newRoom->price_per_night;
            $newAcLabel = (!$acEnabled && $newRoom->hasAcPricing()) ? ' (Non-AC)' : '';

            $openEnded = $booking->isOpenEnded();

            // Nights remaining in the new room (today → check_out_date)
            $nightsInNewRoom = $openEnded ? 0 : max(0, $today->diffInDays($booking->check_out_date));
            $newRoomCharge   = $openEnded ? 0 : $nightsInNewRoom * $newPricePerNight;

            $roomTotal   = $openEnded ? 0 : $carriedCharge + $newRoomCharge;
            $totalAmount = $openEnded ? 0 : $roomTotal + ($booking->extra_guest_charge ?? 0) + ($booking->price_surcharge ?? 0);
            $finalAmount = $openEnded ? 0 : max(0, $totalAmount - ($booking->discount_amount ?? 0));

            // Audit trail
            BookingRoomChange::create([
                'booking_id'       => $booking->id,
                'from_room_id'     => $oldRoom->id,
                'to_room_id'       => $newRoom->id,
                'changed_by'       => Auth::id(),
                'status_at_change' => $booking->status,
                'reason'           => $request->reason,
            ]);

            // Room status transitions (only when guest is already in the room)
            if ($booking->status === 'checked_in') {
                $oldRoom->update(['status' => 'housekeeping']);
                $newRoom->update(['status' => 'occupied']);
            }

            $booking->update([
                'room_id'                    => $newRoom->id,
                'assigned_by'                => Auth::id(),
                'room_change_date'           => $changeDate,
                'room_change_carried_charge' => $carriedCharge,
                'total_amount'               => $totalAmount,
                'final_amount'               => $finalAmount,
            ]);

            // Update invoice with split line items
            if ($booking->invoice) {
                $items = [];

                if ($nightsInOldRoom > 0) {
                    $items[] = [
                        'description' => "Room {$oldRoom->room_number}{$oldAcLabel} ({$nightsInOldRoom} night" . ($nightsInOldRoom != 1 ? 's' : '') . " — until room change)",
                        'amount'      => $oldRoomCharge,
                    ];
                }

                if ($openEnded) {
                    $items[] = [
                        'description' => "Room {$newRoom->room_number}{$newAcLabel} (from {$today->format('d M Y')} — calculated at checkout)",
                        'amount'      => 0,
                    ];
                } else {
                    $items[] = [
                        'description' => "Room {$newRoom->room_number}{$newAcLabel} ({$nightsInNewRoom} night" . ($nightsInNewRoom != 1 ? 's' : '') . " remaining)",
                        'amount'      => $newRoomCharge,
                    ];
                }

                if (($booking->extra_guest_charge ?? 0) > 0) {
                    $extraGuests = max(0, ($booking->adults + $booking->children) - $newRoom->capacity);
                    $items[] = [
                        'description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests != 1 ? 's' : '') . ")",
                        'amount'      => $booking->extra_guest_charge,
                    ];
                }

                $booking->invoice->update([
                    'items'        => $items,
                    'subtotal'     => $totalAmount,
                    'total_amount' => $finalAmount,
                ]);
            }
        });

        return redirect()->route('admin.bookings.show', $booking)
            ->with('success', "Room changed from {$oldRoom->room_number} to {$newRoom->room_number} successfully.");
    }

    public function assignRoom(Request $request, Booking $booking)
    {
        $request->validate(['room_id' => ['required', Rule::exists($this->branchConn() . '.rooms', 'id')]]);
        $booking->update([
            'room_id' => $request->room_id,
            'assigned_by' => Auth::id(),
        ]);
        return back()->with('success', 'Room assigned successfully.');
    }

    public function destroy(Booking $booking)
    {
        $booking->delete();
        return redirect()->route('admin.bookings.index')->with('success', 'Booking deleted.');
    }

    public function checkRoomAvailability(Request $request)
    {
        $request->validate([
            'room_id'       => 'required|integer',
            'check_in_date' => 'required|date',
            'check_out_date'=> 'nullable|date',
        ]);

        $room = Room::findOrFail($request->room_id);
        // When no checkout is provided, check the arrival day by using check_in + 1 day as the
        // window end. Using check_in itself causes a false "available" because the query evaluates
        // existing_checkout > check_in which is FALSE when both are the same date.
        $endForCheck = $request->check_out_date
            ?? Carbon::parse($request->check_in_date)->addDay()->toDateString();
        $excludeId = $request->integer('exclude_booking_id') ?: null;
        $conflict = $room->conflictingBooking($request->check_in_date, $endForCheck, $excludeId);

        if (!$conflict) {
            return response()->json(['available' => true]);
        }

        $openEnded = $conflict->check_out_date === null;
        // For open-ended checked_in stays, allow a future reservation (check-in is after today)
        // with a warning — staff must check out the current guest before that date.
        $checkInDate = Carbon::parse($request->check_in_date);
        $softBlock   = $openEnded
            && $conflict->status === 'checked_in'
            && $checkInDate->gt(Carbon::today());

        return response()->json([
            'available'   => false,
            'open_ended'  => $openEnded,
            'soft_block'  => $softBlock,
            'conflict'    => [
                'id'             => $conflict->id,
                'booking_number' => $conflict->booking_number,
                'customer'       => $conflict->customer->full_name ?? '—',
                'status'         => $conflict->status,
                'check_in'       => $conflict->check_in_date?->format('d M Y'),
                'check_out'      => $conflict->check_out_date?->format('d M Y'),
                'booking_url'    => route('admin.bookings.show', $conflict->id),
            ],
        ]);
    }

    // -------------------------------------------------------------------------
    // Walk-in Quick Check-in (Short Stay)
    // -------------------------------------------------------------------------

    /**
     * Show the walk-in quick check-in form.
     * Loads all short-stay rooms and annotates each with availability + reason.
     */
    public function walkin()
    {
        $branchId = auth()->user()->branch_id ?? session('active_branch_id');

        $today = today()->toDateString();

        $rooms = Room::where('short_stay_enabled', true)
            ->get()
            ->filter(fn($r) => !empty($r->short_stay_rates))
            ->map(function ($room) use ($today) {
                // Determine availability and the human-readable reason if blocked
                if (in_array($room->status, ['maintenance', 'housekeeping'])) {
                    $room->is_available       = false;
                    $room->unavailable_reason = ucfirst($room->status);
                } elseif ($room->status === 'occupied') {
                    $room->is_available       = false;
                    $room->unavailable_reason = 'Occupied';
                } else {
                    // status = 'available' — still check for a reservation today
                    $conflict = $room->conflictingBooking($today, $today);
                    if ($conflict) {
                        $room->is_available       = false;
                        $room->unavailable_reason = 'Has reservation (#' . $conflict->booking_number . ')';
                    } else {
                        $room->is_available       = true;
                        $room->unavailable_reason = null;
                    }
                }
                return $room;
            })
            ->sortByDesc('is_available')
            ->values();

        $paymentMethods = \App\Models\BranchPaymentMethod::where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        $branch     = $branchId ? \App\Models\Branch::find($branchId) : null;
        $company    = app()->bound('current_company') ? app('current_company') : null;
        $canIdScan  = $company && $company->hasFeature('id_scan');

        return view('admin.bookings.walkin', compact('rooms', 'paymentMethods', 'branch', 'canIdScan'));
    }

    /**
     * Create a short-stay booking, immediately check the guest in, and optionally record payment.
     */
    public function storeWalkin(Request $request)
    {
        $validated = $request->validate([
            'branch_id'        => 'required|exists:branches,id',
            'room_id'          => ['required', Rule::exists($this->branchConn() . '.rooms', 'id')],
            'short_stay_hours' => 'required|integer|min:1|max:23',
            'first_name'       => 'required|string|max:100',
            'last_name'        => 'required|string|max:100',
            'phone'            => 'required|string|max:20',
            'id_type'          => 'nullable|string|max:50',
            'id_number'        => 'nullable|string|max:100',
            'id_photo_front'   => 'nullable|image|max:5120',
            'id_photo_back'    => 'nullable|image|max:5120',
            'special_requests' => 'nullable|string|max:500',
            // Optional payment
            'payment_method_id' => 'nullable|exists:branch_payment_methods,id',
            'payment_amount'    => 'nullable|numeric|min:0',
        ]);

        $room = Room::findOrFail($validated['room_id']);

        // Verify the room is still available and has short-stay enabled
        if (!$room->short_stay_enabled || empty($room->short_stay_rates)) {
            return back()->withInput()->withErrors(['room_id' => 'This room does not have short-stay rates configured.']);
        }

        if (!in_array($room->status, ['available'])) {
            return back()->withInput()->withErrors(['room_id' => "Room {$room->room_number} is not available right now (status: {$room->status})."]);
        }

        // Confirm no active conflicting booking for today
        $today = today()->toDateString();
        $conflict = $room->conflictingBooking($today, $today);
        if ($conflict) {
            return back()->withInput()->withErrors(['room_id' => "Room {$room->room_number} already has an active booking (#{$conflict->booking_number})."]);
        }

        // Resolve package price from short_stay_rates
        $shortStayHours = (int) $validated['short_stay_hours'];
        $rates = $room->short_stay_rates ?? [];
        $pkg = collect($rates)->firstWhere('hours', $shortStayHours);
        $packagePrice = $pkg ? (float) $pkg['price'] : 0;
        $packageLabel = ($pkg['label'] ?? null) ?: "{$shortStayHours} Hours";

        // Store ID photos if uploaded
        $frontPhotoPath = $request->hasFile('id_photo_front')
            ? $request->file('id_photo_front')->store('customer-id-photos', 'public')
            : null;
        $backPhotoPath = $request->hasFile('id_photo_back')
            ? $request->file('id_photo_back')->store('customer-id-photos', 'public')
            : null;

        // Find existing customer by phone or create a new one
        $nicDob = null;
        $nicGender = null;
        if (!empty($validated['id_number'])) {
            $nicInfo = \App\Services\NicService::parse($validated['id_number']);
            if ($nicInfo['is_valid']) {
                $nicDob    = $nicInfo['date_of_birth'];
                $nicGender = $nicInfo['gender'];
            }
        }

        $customer = \App\Models\Customer::where('phone', $validated['phone'])->first();
        if (!$customer) {
            $customer = \App\Models\Customer::create([
                'first_name'     => $validated['first_name'],
                'last_name'      => $validated['last_name'],
                'phone'          => $validated['phone'],
                'date_of_birth'  => $nicDob,
                'gender'         => $nicGender,
                'id_type'        => $validated['id_type'] ?? ($nicDob ? 'national_id' : null),
                'id_number'      => $validated['id_number'] ?? null,
                'id_photo_front' => $frontPhotoPath,
                'id_photo_back'  => $backPhotoPath,
            ]);
            \App\Models\CustomerWallet::create(['customer_id' => $customer->id]);
        } else {
            // Update ID details if provided and not already set
            $updates = [];
            if (empty($customer->id_type)        && !empty($validated['id_type']))  $updates['id_type']  = $validated['id_type'];
            if (empty($customer->id_number)       && !empty($validated['id_number'])) $updates['id_number'] = $validated['id_number'];
            if (empty($customer->date_of_birth)  && $nicDob)                         $updates['date_of_birth'] = $nicDob;
            if (empty($customer->gender)         && $nicGender)                      $updates['gender'] = $nicGender;
            if (empty($customer->id_photo_front)  && $frontPhotoPath)  $updates['id_photo_front'] = $frontPhotoPath;
            if (empty($customer->id_photo_back)   && $backPhotoPath)   $updates['id_photo_back']  = $backPhotoPath;
            if (!empty($updates)) $customer->update($updates);
        }

        // Create the booking
        $booking = Booking::create([
            'branch_id'        => $validated['branch_id'],
            'customer_id'      => $customer->id,
            'room_id'          => $room->id,
            'check_in_date'    => today(),
            'check_out_date'   => today(), // same-day for short stay
            'checkin_time'     => now()->format('H:i'),
            'adults'           => 1,
            'children'         => 0,
            'is_short_stay'    => true,
            'short_stay_hours' => $shortStayHours,
            'total_amount'     => $packagePrice,
            'discount_amount'  => 0,
            'extra_guest_charge' => 0,
            'price_surcharge'  => 0,
            'final_amount'     => $packagePrice,
            'ac_enabled'       => true,
            'status'           => 'confirmed',
            'payment_status'   => 'unpaid',
            'special_requests' => $validated['special_requests'] ?? null,
            'created_by'       => Auth::id(),
        ]);

        Invoice::create([
            'booking_id'      => $booking->id,
            'items'           => [
                ['description' => "Room {$room->room_number} — Short Stay ({$packageLabel})", 'amount' => $packagePrice],
            ],
            'subtotal'        => $packagePrice,
            'tax_amount'      => 0,
            'discount_amount' => 0,
            'total_amount'    => $packagePrice,
            'status'          => 'draft',
            'due_date'        => today(),
        ]);

        // Immediately check in — this is a walk-in, the guest is here now
        $booking->checkIn();

        // Record payment if provided
        if (!empty($validated['payment_amount']) && $validated['payment_amount'] > 0) {
            $bankCharge = 0.0;
            $paymentMethodType = 'cash';

            if (!empty($validated['payment_method_id'])) {
                $pm = \App\Models\BranchPaymentMethod::find($validated['payment_method_id']);
                if ($pm) {
                    $paymentMethodType = $pm->type;
                    $bankCharge = $pm->calculateCharge((float) $validated['payment_amount']);
                }
            }

            $netAmount = round((float) $validated['payment_amount'] - $bankCharge, 2);
            $isCash    = $paymentMethodType === 'cash';

            DB::transaction(function () use ($validated, $booking, $customer, $pm, $paymentMethodType, $bankCharge, $netAmount, $isCash) {
                $payment = \App\Models\Payment::create([
                    'booking_id'               => $booking->id,
                    'customer_id'              => $customer->id,
                    'branch_payment_method_id' => $validated['payment_method_id'] ?? null,
                    'payment_type'             => 'booking',
                    'payment_method'           => $paymentMethodType,
                    'amount'                   => (float) $validated['payment_amount'],
                    'bank_charge_amount'       => $bankCharge,
                    'net_amount'               => $netAmount,
                    // Cash stays pending until deposited; card/bank transfer completes immediately
                    'status'                   => $isCash ? 'pending' : 'completed',
                    'processed_by'             => Auth::id(),
                ]);

                // Update booking payment status
                $totalPaid     = (float) $validated['payment_amount'];
                $paymentStatus = $totalPaid >= $booking->final_amount ? 'paid' : 'partial';
                $booking->update(['payment_status' => $paymentStatus]);
                $booking->invoice?->update(
                    $paymentStatus === 'paid'
                        ? ['status' => 'paid', 'paid_at' => now()]
                        : []
                );

                // Only card/bank transfer payments create a pending Hotel Money credit for manager confirmation.
                // Cash payments go to the employee cash deposit queue — hotel money is credited
                // only when the admin confirms the employee's cash deposit.
                if (!$isCash) {
                    $hotelAccount = HotelAccount::where('branch_id', $booking->branch_id)->first();
                    if ($hotelAccount) {
                        $methodLabel = $pm ? $pm->name : ucfirst($paymentMethodType);
                        $hotelAccount->recordPendingCredit(
                            (float) $validated['payment_amount'],
                            $bankCharge,
                            "Payment for booking {$booking->booking_number} via {$methodLabel}",
                            $booking->id,
                            'booking',
                            Auth::id(),
                            $payment->id
                        );
                    }
                }
            });
        }

        $this->smsSend($booking, 'checkin');

        return redirect()->route('admin.bookings.show', $booking)
            ->with('success', "Walk-in check-in complete! Room {$room->room_number} assigned to {$customer->full_name}.");
    }

    /**
     * Recalculate and persist overstay charges for a fixed-stay booking whose
     * checkout date has passed but the guest is still checked in.
     * Idempotent — called on every page load; only writes when amounts have changed.
     */
    private function refreshOverstayCharges(Booking $booking): void
    {
        $room      = $booking->room;
        $acEnabled = $booking->ac_enabled ?? true;
        $pricePerNight = (!$acEnabled && $room->hasAcPricing())
            ? (float) $room->non_ac_price_per_night
            : (float) $room->price_per_night;
        $acLabel = (!$acEnabled && $room->hasAcPricing()) ? ' (Non-AC)' : '';

        // If the room was changed mid-stay, count only from the change date for the current room.
        $effectiveCheckIn  = $booking->room_change_date
            ? Carbon::parse($booking->room_change_date)->startOfDay()
            : Carbon::parse($booking->check_in_date)->startOfDay();
        $scheduledCheckOut = $booking->check_out_date->copy()->startOfDay();
        $today             = Carbon::today();

        $originalNights = max(0, (int) $effectiveCheckIn->diffInDays($scheduledCheckOut));
        $overstayNights = max(0, (int) $scheduledCheckOut->diffInDays($today));

        $carriedCharge    = (float) ($booking->room_change_carried_charge ?? 0);
        $originalCharge   = round($pricePerNight * $originalNights, 2);
        $overstayCharge   = round($pricePerNight * $overstayNights, 2);
        $currentRoomCharge = $originalCharge + $overstayCharge;

        $extraGuestCharge = (float) ($booking->extra_guest_charge ?? 0);
        $priceSurcharge   = (float) ($booking->price_surcharge    ?? 0);

        $booking->loadMissing(['addonItems', 'bookingProducts', 'vehicleRentals', 'roomServiceOrders', 'chatOrders']);
        $addonTotal         = (float) $booking->addonItems->sum('total_price');
        $productTotal       = (float) $booking->bookingProducts->sum('total_selling');
        $vehicleRentalTotal = (float) $booking->vehicleRentals->sum('total_price');
        $roomServiceTotal   = (float) $booking->roomServiceOrders->whereNotIn('status', ['cancelled'])->sum('total_amount');
        $customRequestTotal = (float) $booking->chatOrders->where('order_type', 'custom')->where('status', 'confirmed')->where('total_amount', '>', 0)->sum('total_amount');

        $newTotal = $carriedCharge + $currentRoomCharge + $priceSurcharge + $extraGuestCharge + $addonTotal + $productTotal + $vehicleRentalTotal + $roomServiceTotal + $customRequestTotal;
        $newFinal = max(0, $newTotal - (float) ($booking->discount_amount ?? 0));

        // Only write to DB when something actually changed (idempotent within same day)
        if (abs((float) $booking->total_amount - $newTotal) < 0.01
            && abs((float) $booking->final_amount - $newFinal) < 0.01
        ) {
            return;
        }

        $booking->update(['total_amount' => $newTotal, 'final_amount' => $newFinal]);
        $booking->refresh();

        if (!$booking->invoice) {
            return;
        }

        $items = [];

        if ($carriedCharge > 0) {
            $items[] = ['description' => 'Previous room charges (carried forward)', 'amount' => $carriedCharge];
        }

        $items[] = [
            'description' => "Room {$room->room_number}{$acLabel} ({$originalNights} night" . ($originalNights != 1 ? 's' : '') . ")",
            'amount'      => $originalCharge + $priceSurcharge,
        ];

        if ($overstayNights > 0) {
            $items[] = [
                'description' => "Overstay charge ({$overstayNights} night" . ($overstayNights != 1 ? 's' : '') . ")",
                'amount'      => $overstayCharge,
            ];
        }

        if ($extraGuestCharge > 0) {
            $extraGuests = max(0, ($booking->adults + $booking->children) - $room->capacity);
            $items[] = [
                'description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests != 1 ? 's' : '') . ")",
                'amount'      => $extraGuestCharge,
            ];
        }

        $booking->invoice->update([
            'items'        => $items,
            'subtotal'     => $newTotal,
            'total_amount' => $newFinal,
        ]);
    }

    /**
     * Fire an SMS for a booking event (booking / checkin / checkout).
     * Silently skips if SMS is not configured or the customer has no phone.
     */
    private function smsSend(Booking $booking, string $event): void
    {
        try {
            $branch = $booking->branch ?? $booking->room?->branch;
            if (!$branch) return;

            $sms = SmsService::forBranch($branch);
            if (!$sms->isEnabled()) return;

            $customer = $booking->customer;
            if (!$customer || empty($customer->phone)) return;

            $phone      = $customer->phone;
            $guestName  = $customer->full_name;
            $bookingNo  = $booking->booking_number;
            $room       = $booking->room?->room_number ?? '—';
            $checkIn    = $booking->check_in_date?->format('d M Y') ?? '—';
            $checkOut   = $booking->check_out_date?->format('d M Y') ?? 'Open-ended';

            match ($event) {
                'booking'  => $sms->sendBookingConfirmation($phone, $guestName, $bookingNo, $room, $checkIn, $checkOut),
                'checkin'  => $sms->sendCheckIn($phone, $guestName, $bookingNo, $room, $checkOut),
                'checkout' => $sms->sendCheckOut($phone, $guestName, $bookingNo, $room),
                default    => null,
            };
        } catch (\Throwable) {
            // Never let SMS failure break the main flow
        }
    }
}
