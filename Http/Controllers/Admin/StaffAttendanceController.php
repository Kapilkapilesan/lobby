<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Models\StaffAttendance;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;

class StaffAttendanceController extends Controller
{
    /**
     * Attendance dashboard — shows today's status, flagged missed punch-outs.
     */
    public function index(Request $request)
    {
        $date = $request->date ? Carbon::parse($request->date) : today();

        // All staff with their attendance for the selected date
        $staff = Staff::with([
            'user',
            'attendance' => fn($q) => $q->whereDate('date', $date)->latest('punch_in'),
            'activeAttendance',
        ])->where('status', 'active')->get();

        // Flagged: open punch-ins from PREVIOUS days (forgot to punch out)
        $flagged = StaffAttendance::with('staff.user')
            ->whereNull('punch_out')
            ->whereDate('punch_in', '<', today())
            ->orderBy('punch_in')
            ->get();

        // Currently punched in today
        $punchedInNow = StaffAttendance::with('staff.user')
            ->whereNull('punch_out')
            ->whereDate('punch_in', today())
            ->orderBy('punch_in')
            ->get();

        // Monthly summary for filter month
        $month = $request->month ? Carbon::parse($request->month . '-01') : now()->startOfMonth();
        $monthlyStats = StaffAttendance::selectRaw('staff_id, COUNT(*) as days_present, SUM(duration_minutes) as total_minutes, SUM(CASE WHEN punch_out IS NULL THEN 1 ELSE 0 END) as missed_punchouts')
            ->whereYear('date', $month->year)
            ->whereMonth('date', $month->month)
            ->groupBy('staff_id')
            ->get()
            ->keyBy('staff_id');

        return view('admin.staff.attendance.index', compact('staff', 'flagged', 'punchedInNow', 'date', 'month', 'monthlyStats'));
    }

    /**
     * Not-clocked-in landing page.
     */
    public function notClockedIn(Request $request)
    {
        $company         = app()->bound('current_company') ? app('current_company') : null;
        $canFaceId       = $company ? $company->hasFeature('face_id_attendance') : false;
        $hasFaceEnrolled = $canFaceId && (bool) auth()->user()->staff?->face_descriptor;
        $autoFaceId      = $hasFaceEnrolled && !session('clocked_out') && !$request->has('clocked_out');
        return view('admin.not_clocked_in', compact('canFaceId', 'hasFaceEnrolled', 'autoFaceId'));
    }

    /**
     * Staff punches themselves in from the "not clocked in" screen.
     */
    public function selfPunchIn(Request $request)
    {
        $staff = auth()->user()->staff;

        if (!$staff) {
            return redirect()->route('admin.not-clocked-in')->with('error', 'No staff record found for your account.');
        }

        $open = StaffAttendance::where('staff_id', $staff->id)
            ->whereNull('punch_out')
            ->whereDate('date', today())
            ->first();

        if ($open) {
            return redirect()->route('admin.dashboard');
        }

        StaffAttendance::create([
            'staff_id'   => $staff->id,
            'date'       => today(),
            'punch_in'   => now(),
            'status'     => 'incomplete',
            'created_by' => auth()->id(),
        ]);

        return redirect()->route('admin.dashboard')->with('success', 'You are now clocked in. Good ' . (now()->hour < 12 ? 'morning' : (now()->hour < 17 ? 'afternoon' : 'evening')) . ', ' . auth()->user()->name . '!');
    }

    /**
     * Staff clocks themselves out via the header button.
     */
    public function selfPunchOut(Request $request, StaffAttendance $attendance)
    {
        // Ensure the record belongs to the logged-in user's staff
        if ($attendance->staff_id !== auth()->user()->staff?->id) {
            abort(403);
        }

        if ($attendance->punch_out) {
            return redirect()->back();
        }

        $punchOut = now();
        $minutes  = (int) $attendance->punch_in->diffInMinutes($punchOut);

        $attendance->update([
            'punch_out'        => $punchOut,
            'duration_minutes' => $minutes,
            'status'           => 'present',
        ]);

        return redirect()->route('admin.not-clocked-in')
            ->with('success', 'You have clocked out. Worked ' . $attendance->fresh()->duration_formatted . '. See you next time!')
            ->with('clocked_out', true);
    }

    /**
     * Punch in a staff member.
     */
    public function punchIn(Request $request, Staff $staff)
    {
        // Prevent double punch-in
        $open = StaffAttendance::where('staff_id', $staff->id)
            ->whereNull('punch_out')
            ->whereDate('date', today())
            ->first();

        if ($open) {
            return back()->with('error', "{$staff->user->name} already has an open punch-in from " . $open->punch_in->format('M d, H:i') . '. Please punch out first.');
        }

        StaffAttendance::create([
            'staff_id'   => $staff->id,
            'date'       => today(),
            'punch_in'   => now(),
            'status'     => 'incomplete',
            'notes'      => $request->notes,
            'created_by' => auth()->id(),
        ]);

        return back()->with('success', "{$staff->user->name} punched in at " . now()->format('H:i') . '.');
    }

    /**
     * Punch out a staff member.
     */
    public function punchOut(Request $request, StaffAttendance $attendance)
    {
        if ($attendance->punch_out) {
            return back()->with('error', 'This record already has a punch-out time.');
        }

        $punchOut = now();
        $minutes  = (int) $attendance->punch_in->diffInMinutes($punchOut);

        $attendance->update([
            'punch_out'        => $punchOut,
            'duration_minutes' => $minutes,
            'status'           => 'present',
            'notes'            => $request->notes ?? $attendance->notes,
        ]);

        return back()->with('success', "{$attendance->staff->user->name} punched out at " . $punchOut->format('H:i') . " ({$attendance->duration_formatted} worked).");
    }

    /**
     * Manually close a flagged missed punch-out with a custom punch-out time.
     */
    public function closeMissed(Request $request, StaffAttendance $attendance)
    {
        $request->validate([
            'punch_out' => 'required|date|after:' . $attendance->punch_in,
        ]);

        $punchOut = Carbon::parse($request->punch_out);
        $minutes  = (int) $attendance->punch_in->diffInMinutes($punchOut);

        $attendance->update([
            'punch_out'        => $punchOut,
            'duration_minutes' => $minutes,
            'status'           => 'auto_closed',
            'notes'            => $request->notes ?? 'Manually closed by admin',
        ]);

        return back()->with('success', "Attendance record closed for {$attendance->staff->user->name}.");
    }

    /**
     * Verify face and clock in the authenticated staff member.
     */
    public function faceClockIn(Request $request)
    {
        $company = app()->bound('current_company') ? app('current_company') : null;
        if (!$company || !$company->hasFeature('face_id_attendance')) {
            return response()->json(['success' => false, 'message' => 'Face ID Attendance is not available on your current plan.'], 403);
        }

        $request->validate(['descriptor' => 'required|array|min:100']);

        $staff = auth()->user()->staff;

        if (!$staff) {
            return response()->json(['success' => false, 'message' => 'No staff record linked to your account.']);
        }

        if (!$staff->face_descriptor) {
            return response()->json(['success' => false, 'message' => 'No face enrolled. Ask an admin to enroll your face first.']);
        }

        $distance = $this->euclideanDistance($request->descriptor, $staff->face_descriptor);

        if ($distance > 0.5) {
            return response()->json(['success' => false, 'message' => 'Face not recognized. Please try again.']);
        }

        $photoPath = $this->saveFacePhoto($request->photo, 'in');

        $open = StaffAttendance::where('staff_id', $staff->id)
            ->whereNull('punch_out')
            ->whereDate('date', today())
            ->first();

        if ($open) {
            return response()->json(['success' => false, 'message' => 'You are already clocked in today.']);
        }

        StaffAttendance::create([
            'staff_id'      => $staff->id,
            'date'          => today(),
            'punch_in'      => now(),
            'status'        => 'incomplete',
            'created_by'    => auth()->id(),
            'face_photo_in' => $photoPath,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Welcome, ' . auth()->user()->name . '! Clocked in at ' . now()->format('H:i') . '.',
        ]);
    }

    /**
     * Verify face and clock out the authenticated staff member.
     */
    public function faceClockOut(Request $request, StaffAttendance $attendance)
    {
        $company = app()->bound('current_company') ? app('current_company') : null;
        if (!$company || !$company->hasFeature('face_id_attendance')) {
            return response()->json(['success' => false, 'message' => 'Face ID Attendance is not available on your current plan.'], 403);
        }

        if ($attendance->staff_id !== auth()->user()->staff?->id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized.']);
        }

        $request->validate(['descriptor' => 'required|array|min:100']);

        $staff = auth()->user()->staff;

        if (!$staff->face_descriptor) {
            return response()->json(['success' => false, 'message' => 'No face enrolled. Ask an admin to enroll your face first.']);
        }

        $distance = $this->euclideanDistance($request->descriptor, $staff->face_descriptor);

        if ($distance > 0.5) {
            return response()->json(['success' => false, 'message' => 'Face not recognized. Please try again.']);
        }

        if ($attendance->punch_out) {
            return response()->json(['success' => false, 'message' => 'Already clocked out.']);
        }

        $punchOut  = now();
        $minutes   = (int) $attendance->punch_in->diffInMinutes($punchOut);
        $photoPath = $this->saveFacePhoto($request->photo, 'out');

        $attendance->update([
            'punch_out'        => $punchOut,
            'duration_minutes' => $minutes,
            'status'           => 'present',
            'face_photo_out'   => $photoPath,
        ]);

        $h = intdiv($minutes, 60);
        $m = $minutes % 60;

        return response()->json([
            'success'  => true,
            'message'  => 'Clocked out. Worked ' . $h . 'h ' . $m . 'm. See you next time!',
            'redirect' => route('admin.not-clocked-in') . '?clocked_out=1',
        ]);
    }

    private function saveFacePhoto(?string $base64, string $type): ?string
    {
        if (!$base64 || !str_starts_with($base64, 'data:image')) {
            return null;
        }
        $data     = base64_decode(preg_replace('/^data:image\/\w+;base64,/', '', $base64));
        $filename = 'face-captures/' . now()->format('Ymd') . '/' . uniqid('face_' . $type . '_') . '.jpg';
        \Storage::disk('public')->put($filename, $data);
        return $filename;
    }

    private function euclideanDistance(array $a, array $b): float
    {
        $sum = 0;
        foreach ($a as $i => $v) {
            $sum += ($v - ($b[$i] ?? 0)) ** 2;
        }
        return sqrt($sum);
    }

    /**
     * Attendance history for a single staff member.
     */
    public function staffHistory(Request $request, Staff $staff)
    {
        $month   = $request->month ? Carbon::parse($request->month . '-01') : now()->startOfMonth();
        $records = StaffAttendance::where('staff_id', $staff->id)
            ->whereYear('date', $month->year)
            ->whereMonth('date', $month->month)
            ->orderByDesc('date')
            ->get();

        $totalMinutes  = $records->whereNotNull('punch_out')->sum('duration_minutes');
        $missedCount   = $records->whereNull('punch_out')->count();
        $presentCount  = $records->whereNotNull('punch_out')->count();

        return view('admin.staff.attendance.history', compact('staff', 'records', 'month', 'totalMinutes', 'missedCount', 'presentCount'));
    }
}
