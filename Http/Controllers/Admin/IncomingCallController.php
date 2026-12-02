<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Branch;
use App\Models\Customer;
use App\Models\CustomerWallet;
use App\Models\GuestRegistrationToken;
use App\Models\IncomingCall;
use App\Models\Invoice;
use App\Models\Room;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

class IncomingCallController extends Controller
{
    public function index()
    {
        $branchId = $this->branchId();
        $calls = IncomingCall::forBranch($branchId)
            ->with(['customer', 'createdBy'])
            ->latest()
            ->paginate(25);

        return view('admin.calls.index', compact('calls'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'caller_name' => 'nullable|string|max:100',
            'phone'       => 'required|string|max:20',
            'purpose'     => 'nullable|string|max:255',
            'notes'       => 'nullable|string',
        ]);

        $branchId = $this->branchId();
        $validated['branch_id']  = $branchId;
        $validated['created_by'] = auth()->id();
        $validated['status']     = 'new';

        $call = IncomingCall::create($validated);

        // Send thank you SMS
        $smsSent = false;
        if ($branchId && $call->phone) {
            try {
                $branch = Branch::find($branchId);
                if ($branch) {
                    $sms    = SmsService::forBranch($branch);
                    $name   = $call->caller_name ?: 'Valued Guest';
                    $result = $sms->sendCallThankYou($call->phone, $name);
                    $smsSent = $result['success'];
                }
            } catch (\Throwable) {
                // silent
            }
        }

        $call->update(['sms_sent' => $smsSent]);

        return response()->json([
            'success'  => true,
            'sms_sent' => $smsSent,
            'call'     => $call->fresh(['customer', 'createdBy']),
        ]);
    }

    /**
     * AJAX: get all calls for a given phone number.
     */
    public function history(Request $request)
    {
        $phone    = $request->query('phone');
        $branchId = $this->branchId();

        $calls = IncomingCall::forBranch($branchId)
            ->where('phone', $phone)
            ->with(['customer', 'createdBy'])
            ->latest()
            ->get();

        return response()->json($calls);
    }

    /**
     * Convert a logged call into a new customer.
     */
    public function convertToCustomer(Request $request, IncomingCall $incomingCall)
    {
        $validated = $request->validate([
            'first_name'    => 'required|string|max:100',
            'last_name'     => 'required|string|max:100',
            'email'         => 'nullable|email|max:150',
            'phone'         => 'required|string|max:20',
            'date_of_birth' => 'nullable|date',
            'nationality'   => 'nullable|string|max:50',
        ]);

        // Age check
        if (!empty($validated['date_of_birth'])) {
            $age = \Carbon\Carbon::parse($validated['date_of_birth'])->age;
            if ($age < 18) {
                return response()->json(['error' => 'Guests under 18 cannot be registered.'], 422);
            }
        }

        $customer = Customer::create([
            'branch_id'     => $incomingCall->branch_id,
            'first_name'    => $validated['first_name'],
            'last_name'     => $validated['last_name'],
            'email'         => $validated['email'] ?: null,
            'phone'         => $validated['phone'],
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'nationality'   => $validated['nationality'] ?? null,
        ]);

        CustomerWallet::create(['customer_id' => $customer->id]);

        $incomingCall->update([
            'customer_id' => $customer->id,
            'status'      => 'converted',
        ]);

        return response()->json([
            'success'      => true,
            'customer_id'  => $customer->id,
            'customer_url' => route('admin.customers.show', $customer),
        ]);
    }

    /**
     * Generate (or return) a registration link.
     * Pass ?send=1 to also send it via SMS.
     */
    public function sendRegistrationLink(Request $request, IncomingCall $incomingCall)
    {
        // Generate token if not yet created
        if (!$incomingCall->registration_token) {
            $token = Str::random(48);
            $incomingCall->update(['registration_token' => $token]);

            // Write lookup record so GuestRegistrationController can find the
            // branch DB without auth context (token → branch_id mapping).
            GuestRegistrationToken::updateOrCreate(
                ['token'     => $token],
                ['branch_id' => $incomingCall->branch_id]
            );
        }

        $link    = route('guest.register', $incomingCall->registration_token);
        $smsSent = false;

        if ($request->boolean('send')) {
            try {
                $branch = Branch::find($incomingCall->branch_id);
                if ($branch) {
                    $sms    = SmsService::forBranch($branch);
                    $name   = $incomingCall->caller_name ?: 'Valued Guest';
                    $hotel  = $branch->name;
                    $msg    = "Dear {$name}, {$hotel} has sent you a reservation form. Please fill in your details here: {$link}";
                    $result = $sms->send($incomingCall->phone, $msg);
                    $smsSent = $result['success'];
                }
            } catch (\Throwable) {
                // silent
            }
        }

        return response()->json([
            'success'  => true,
            'link'     => $link,
            'sms_sent' => $smsSent,
        ]);
    }

    /**
     * Return available rooms for a branch (for the booking modal).
     */
    public function availableRooms(Request $request)
    {
        $branchId   = $this->branchId();
        $checkIn    = $request->query('check_in');
        $checkOut   = $request->query('check_out');
        $roomType   = $request->query('room_type');

        // Exclude only permanently non-bookable rooms; 'occupied' rooms can still
        // be reserved for future dates if there is no booking conflict.
        $rooms = Room::where('branch_id', $branchId)
            ->whereNotIn('status', ['maintenance', 'out_of_order'])
            ->when($roomType, fn($q) => $q->where('room_type', 'like', "%{$roomType}%"))
            ->get();

        if ($checkIn) {
            $checkOutDate = $checkOut ?? '9999-12-31';
            // Check booking conflicts directly — skip the current-status check so
            // a currently-occupied room that is free on the requested dates shows up.
            $rooms = $rooms->filter(function ($r) use ($checkIn, $checkOutDate) {
                return !$r->bookings()
                    ->whereIn('status', ['reserved', 'confirmed', 'checked_in'])
                    ->where('check_in_date', '<', $checkOutDate)
                    ->where(function ($q) use ($checkIn) {
                        $q->whereNull('check_out_date')
                          ->orWhere('check_out_date', '>', $checkIn);
                    })->exists();
            });
        }

        return response()->json($rooms->values()->map(fn($r) => [
            'id'              => $r->id,
            'room_number'     => $r->room_number,
            'room_type'       => $r->room_type,
            'price_per_night' => $r->price_per_night,
            'capacity'        => $r->capacity,
        ]));
    }

    /**
     * Create a customer and one booking per room from submitted registration data.
     * Mirrors group booking logic: per-room dates, conflict checking, auto-status,
     * discount/extra-guest-charge, and proper invoicing.
     */
    public function createCustomerAndBooking(Request $request, IncomingCall $incomingCall)
    {
        $validated = $request->validate([
            'first_name'                  => 'required|string|max:100',
            'last_name'                   => 'required|string|max:100',
            'email'                       => 'nullable|email|max:150',
            'phone'                       => 'required|string|max:20',
            'date_of_birth'               => 'nullable|date',
            'nationality'                 => 'nullable|string|max:50',
            'rooms'                       => 'required|array|min:1',
            'rooms.*.room_id'             => 'required|integer',
            'rooms.*.check_in_date'       => 'required|date',
            'rooms.*.check_out_date'      => 'nullable|date',
            'rooms.*.adults'              => 'nullable|integer|min:1',
            'rooms.*.children'            => 'nullable|integer|min:0',
            'rooms.*.discount_amount'     => 'nullable|numeric|min:0',
            'rooms.*.extra_guest_charge'  => 'nullable|numeric|min:0',
            'rooms.*.special_requests'    => 'nullable|string',
        ]);

        // Age check
        if (!empty($validated['date_of_birth'])) {
            $age = \Carbon\Carbon::parse($validated['date_of_birth'])->age;
            if ($age < 18) {
                return response()->json(['error' => 'Guests under 18 cannot be registered.'], 422);
            }
        }

        // Duplicate room check
        $roomIds = array_column($validated['rooms'], 'room_id');
        if (count($roomIds) !== count(array_unique($roomIds))) {
            return response()->json(['error' => 'Each room must be unique — remove duplicate room selections.'], 422);
        }

        // Pre-check availability for every room before creating anything
        $conflictErrors = [];
        foreach ($validated['rooms'] as $roomData) {
            $room = Room::where('branch_id', $incomingCall->branch_id)->find($roomData['room_id']);
            if (!$room) {
                return response()->json(['error' => "Room ID {$roomData['room_id']} not found in this branch."], 422);
            }
            $checkOutForConflict = $roomData['check_out_date'] ?? '9999-12-31';
            $conflict = $room->conflictingBooking($roomData['check_in_date'], $checkOutForConflict);
            if ($conflict) {
                $softBlock = $conflict->check_out_date === null
                    && $conflict->status === 'checked_in'
                    && \Carbon\Carbon::parse($roomData['check_in_date'])->gt(\Carbon\Carbon::today());
                if (!$softBlock) {
                    $conflictErrors[] = "Room {$room->room_number}: " . (
                        $conflict->check_out_date === null
                            ? "has a guest currently checked in (#{$conflict->booking_number})."
                            : "already booked for those dates (#{$conflict->booking_number})."
                    );
                }
            }
        }
        if (!empty($conflictErrors)) {
            return response()->json(['error' => implode(' ', $conflictErrors)], 422);
        }

        // Build customer attributes; only include photo fields when the columns exist
        $customerData = [
            'first_name'    => $validated['first_name'],
            'last_name'     => $validated['last_name'],
            'email'         => $validated['email'] ?? null,
            'phone'         => $validated['phone'],
            'date_of_birth' => $validated['date_of_birth'] ?? null,
            'nationality'   => $validated['nationality'] ?? null,
        ];
        $regData = is_array($incomingCall->registration_data) ? $incomingCall->registration_data : [];
        if (!empty($regData['id_photo_front'])) {
            $customerData['id_photo_front'] = $regData['id_photo_front'];
        }
        if (!empty($regData['id_photo_back'])) {
            $customerData['id_photo_back'] = $regData['id_photo_back'];
        }

        try {
            $customer = Customer::create($customerData);
        } catch (\Throwable $e) {
            // Retry without photo fields in case the columns don't exist on this branch DB
            if (str_contains($e->getMessage(), 'id_photo')) {
                unset($customerData['id_photo_front'], $customerData['id_photo_back']);
                $customer = Customer::create($customerData);
            } else {
                return response()->json(['error' => 'Could not create customer: ' . $e->getMessage()], 500);
            }
        }

        CustomerWallet::create(['customer_id' => $customer->id]);

        $bookings = [];
        try {
            foreach ($validated['rooms'] as $roomData) {
                $room             = Room::where('branch_id', $incomingCall->branch_id)->find($roomData['room_id']);
                $checkIn          = $roomData['check_in_date'];
                $checkOut         = $roomData['check_out_date'] ?? null;
                $openEnded        = $checkOut === null;
                $nights           = $openEnded ? 0 : \Carbon\Carbon::parse($checkIn)->diffInDays($checkOut);
                $discountAmount   = (float) ($roomData['discount_amount']    ?? 0);
                $extraGuestCharge = (float) ($roomData['extra_guest_charge'] ?? 0);
                $roomCost         = round((float) $room->price_per_night * $nights, 2);
                $totalAmount      = $openEnded ? 0 : $roomCost + $extraGuestCharge;
                $finalAmount      = $openEnded ? 0 : max(0, $totalAmount - $discountAmount);

                // Auto-status: future check-in → reserved, today/past → confirmed
                $bookingStatus = \Carbon\Carbon::parse($checkIn)->gt(\Carbon\Carbon::today())
                    ? 'reserved'
                    : 'confirmed';

                $booking = Booking::create([
                    'branch_id'         => $incomingCall->branch_id,
                    'customer_id'       => $customer->id,
                    'room_id'           => $room->id,
                    'check_in_date'     => $checkIn,
                    'check_out_date'    => $checkOut,
                    'adults'            => $roomData['adults']   ?? 1,
                    'children'          => $roomData['children'] ?? 0,
                    'special_requests'  => $roomData['special_requests'] ?? null,
                    'total_amount'      => $totalAmount,
                    'discount_amount'   => $discountAmount,
                    'extra_guest_charge'=> $extraGuestCharge,
                    'price_surcharge'   => 0,
                    'final_amount'      => $finalAmount,
                    'status'            => $bookingStatus,
                    'payment_status'    => 'unpaid',
                    'ac_enabled'        => true,
                    'created_by'        => Auth::id(),
                ]);

                $invoiceItems = $openEnded
                    ? [['description' => "Room {$room->room_number} (open-ended — calculated at checkout)", 'amount' => 0]]
                    : [['description' => "Room {$room->room_number} ({$nights} night" . ($nights !== 1 ? 's' : '') . ")", 'amount' => $roomCost]];

                if (!$openEnded && $extraGuestCharge > 0) {
                    $extraGuests = max(0, (($roomData['adults'] ?? 1) + ($roomData['children'] ?? 0)) - $room->capacity);
                    $invoiceItems[] = [
                        'description' => "Extra guest charge ({$extraGuests} extra guest" . ($extraGuests !== 1 ? 's' : '') . ")",
                        'amount'      => $extraGuestCharge,
                    ];
                }

                Invoice::create([
                    'booking_id'      => $booking->id,
                    'items'           => $invoiceItems,
                    'subtotal'        => $totalAmount,
                    'tax_amount'      => 0,
                    'discount_amount' => $discountAmount,
                    'total_amount'    => $finalAmount,
                    'status'          => 'draft',
                    'due_date'        => $checkOut ?? now()->addDay(),
                ]);

                $bookings[] = $booking;
            }
        } catch (\Throwable $e) {
            return response()->json(['error' => 'Could not create booking: ' . $e->getMessage()], 500);
        }

        $incomingCall->update([
            'customer_id' => $customer->id,
            'status'      => 'converted',
        ]);

        return response()->json([
            'success'      => true,
            'customer_url' => route('admin.customers.show', $customer),
            'bookings'     => collect($bookings)->map(fn($b) => [
                'booking_number' => $b->booking_number,
                'url'            => route('admin.bookings.show', $b),
            ]),
            'booking_number' => $bookings[0]->booking_number ?? null,
            'booking_url'    => isset($bookings[0]) ? route('admin.bookings.show', $bookings[0]) : null,
        ]);
    }

    public function updateStatus(Request $request, IncomingCall $incomingCall)
    {
        $request->validate(['status' => 'required|in:new,followed_up,converted']);
        $incomingCall->update(['status' => $request->status]);
        return response()->json(['success' => true]);
    }

    private function branchId(): ?int
    {
        return auth()->user()->branch_id ?? session('active_branch_id');
    }
}
