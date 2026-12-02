<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\GuestRegistrationToken;
use App\Models\IncomingCall;
use App\Models\NotificationLog;
use App\Models\RoomType;
use App\Services\BranchDatabaseManager;
use Illuminate\Http\Request;

class GuestRegistrationController extends Controller
{
    public function show(string $token)
    {
        [$call, $branch, $roomTypes] = $this->resolveCallFromToken($token);

        return view('guest.register', compact('call', 'branch', 'roomTypes'));
    }

    public function store(Request $request, string $token)
    {
        [$call, $branch, $roomTypes] = $this->resolveCallFromToken($token);

        if ($call->registration_submitted_at) {
            return redirect()->back()->with('already_submitted', true);
        }

        $validated = $request->validate([
            'first_name'    => 'required|string|max:100',
            'last_name'     => 'required|string|max:100',
            'email'         => 'nullable|email|max:150',
            'phone'         => 'required|string|max:20',
            'date_of_birth' => 'required|date',
            'nationality'   => 'nullable|string|max:50',
            'checkin_date'  => 'required|date|after_or_equal:today',
            'room_type'       => 'nullable|string|max:100',
            'room_preferences'=> 'nullable|string',
            'id_type'       => 'nullable|string|max:50',
            'id_number'     => 'nullable|string|max:50',
            'id_photo_front'=> 'nullable|image|max:5120',
            'id_photo_back' => 'nullable|image|max:5120',
            'notes'         => 'nullable|string|max:500',
        ]);

        // Upload ID photos
        if ($request->hasFile('id_photo_front')) {
            $validated['id_photo_front'] = $request->file('id_photo_front')
                ->store('guest-registrations', 'public');
        }
        if ($request->hasFile('id_photo_back')) {
            $validated['id_photo_back'] = $request->file('id_photo_back')
                ->store('guest-registrations', 'public');
        }

        $guestName = trim($validated['first_name'] . ' ' . $validated['last_name']);

        $call->update([
            'registration_data'         => $validated,
            'registration_submitted_at' => now(),
            'caller_name'               => $call->caller_name ?: $guestName,
        ]);

        // In-app notification for admin staff
        try {
            NotificationLog::create([
                'type'    => 'guest_registration',
                'title'   => 'Guest Form Submitted',
                'message' => "{$guestName} has submitted their registration form.",
                'url'     => route('admin.calls.index'),
                'channel' => 'in_app',
                'status'  => 'sent',
                'sent_at' => now(),
            ]);
        } catch (\Throwable) {
            // silent — don't block the guest's success page
        }

        return view('guest.register-success', compact('call', 'branch', 'roomTypes'));
    }

    /**
     * Resolve call, branch and room types from a registration token.
     * Looks up branch via the main-DB GuestRegistrationToken table, then
     * configures the branch DB connection so BranchModel queries work correctly.
     */
    private function resolveCallFromToken(string $token): array
    {
        // Main DB lookup: token → branch_id
        $tokenRecord = GuestRegistrationToken::where('token', $token)->firstOrFail();
        $branch      = Branch::findOrFail($tokenRecord->branch_id);

        // Configure branch DB connection so IncomingCall / RoomType / NotificationLog
        // all route to the correct tenant database.
        app(BranchDatabaseManager::class)->configureBranchConnection($branch);

        $call      = IncomingCall::where('registration_token', $token)->firstOrFail();
        $roomTypes = RoomType::where('branch_id', $branch->id)
            ->orderBy('sort_order')->orderBy('name')->get();

        return [$call, $branch, $roomTypes];
    }
}
