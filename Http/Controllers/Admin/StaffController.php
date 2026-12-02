<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\StaffPermission;
use App\Models\Branch;
use App\Models\Staff;
use App\Models\StaffDocument;
use App\Models\StaffRelative;
use App\Models\StaffSchedule;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class StaffController extends Controller
{
    public function index(Request $request)
    {
        $query = Staff::with(['user', 'branch']);

        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->department) {
            $query->where('department', $request->department);
        }
        if ($request->status) {
            $query->where('status', $request->status);
        }

        $staff = $query->paginate(15);
        $branches = Branch::where('status', 'active')->get();
        return view('admin.staff.index', compact('staff', 'branches'));
    }

    public function create()
    {
        $branches = Branch::where('status', 'active')->get();
        return view('admin.staff.create', compact('branches'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name'       => 'required|string|max:255',
            'email'      => 'required|email|unique:users,email',
            'phone'      => 'nullable|string|max:30',
            'password'   => 'required|string|min:8',
            'branch_id'  => 'required|exists:branches,id',
            'department' => 'required|in:front_desk,housekeeping,maintenance,restaurant,management,security,accounting',
            'position'   => 'required|string|max:100',
            'salary'     => 'required|numeric|min:0',
            'hire_date'  => 'required|date',
            'status'     => 'required|in:active,inactive,on_leave',
        ]);

        $user = User::create([
            'name'        => $validated['name'],
            'email'       => $validated['email'],
            'phone'       => $validated['phone'] ?? null,
            'password'    => Hash::make($validated['password']),
            'role'        => 'branch_staff',
            'branch_id'   => $validated['branch_id'],
            'permissions' => ['calls'],   // staff can log/view incoming calls by default
        ]);

        Staff::create([
            'user_id' => $user->id,
            'branch_id' => $validated['branch_id'],
            'department' => $validated['department'],
            'position' => $validated['position'],
            'salary' => $validated['salary'],
            'hire_date' => $validated['hire_date'],
            'status' => $validated['status'],
        ]);

        return redirect()->route('admin.staff.index')->with('success', 'Staff member created.');
    }

    public function show(Staff $staff)
    {
        $staff->load(['user', 'branch', 'schedules' => fn($q) => $q->latest()->take(10), 'documents', 'relatives']);
        $company   = app()->bound('current_company') ? app('current_company') : null;
        $canFaceId = $company ? $company->hasFeature('face_id_attendance') : false;
        return view('admin.staff.show', compact('staff', 'canFaceId'));
    }

    public function uploadDocument(Request $request, Staff $staff)
    {
        $request->validate([
            'type' => 'required|in:id_card_front,id_card_back,police_clearance',
            'file' => 'required|file|mimes:jpg,jpeg,png,pdf|max:10240',
        ]);

        // Delete old file if replacing
        $existing = $staff->documents()->where('type', $request->type)->first();
        if ($existing) {
            Storage::disk('public')->delete($existing->file_path);
            $existing->delete();
        }

        $path = $request->file('file')->store("staff_documents/{$staff->id}", 'public');

        $staff->documents()->create([
            'type'      => $request->type,
            'file_path' => $path,
        ]);

        return back()->with('success', StaffDocument::$types[$request->type] . ' uploaded.');
    }

    public function deleteDocument(Staff $staff, StaffDocument $document)
    {
        Storage::disk('public')->delete($document->file_path);
        $document->delete();
        return back()->with('success', 'Document deleted.');
    }

    public function storeRelative(Request $request, Staff $staff)
    {
        $validated = $request->validate([
            'name'         => 'required|string|max:255',
            'relationship' => 'required|string|max:100',
            'phone'        => 'nullable|string|max:30',
        ]);

        $staff->relatives()->create($validated);
        return back()->with('success', 'Contact added.');
    }

    public function updateRelative(Request $request, Staff $staff, StaffRelative $relative)
    {
        $validated = $request->validate([
            'name'         => 'required|string|max:255',
            'relationship' => 'required|string|max:100',
            'phone'        => 'nullable|string|max:30',
        ]);

        $relative->update($validated);
        return back()->with('success', 'Contact updated.');
    }

    public function destroyRelative(Staff $staff, StaffRelative $relative)
    {
        $relative->delete();
        return back()->with('success', 'Contact removed.');
    }

    public function edit(Staff $staff)
    {
        $branches = Branch::where('status', 'active')->get();
        return view('admin.staff.edit', compact('staff', 'branches'));
    }

    public function update(Request $request, Staff $staff)
    {
        $validated = $request->validate([
            'branch_id'  => 'required|exists:branches,id',
            'phone'      => 'nullable|string|max:30',
            'department' => 'required|in:front_desk,housekeeping,maintenance,restaurant,management,security,accounting',
            'position'   => 'required|string|max:100',
            'salary'     => 'required|numeric|min:0',
            'hire_date'  => 'required|date',
            'status'     => 'required|in:active,inactive,on_leave',
        ]);

        $staff->update($validated);
        $staff->user->update([
            'branch_id' => $validated['branch_id'],
            'phone'     => $validated['phone'] ?? null,
        ]);

        return redirect()->route('admin.staff.show', $staff)->with('success', 'Staff updated.');
    }

    public function destroy(Staff $staff)
    {
        $staff->user->delete();
        return redirect()->route('admin.staff.index')->with('success', 'Staff deleted.');
    }

    public function schedules(Staff $staff)
    {
        $schedules = $staff->schedules()->latest()->paginate(15);
        return view('admin.staff.schedules', compact('staff', 'schedules'));
    }

    public function savePermissions(Request $request, Staff $staff)
    {
        $validModules = array_keys(StaffPermission::$modules);
        $permissions = array_intersect($request->input('permissions', []), $validModules);

        $staff->user->update(['permissions' => array_values($permissions)]);

        return back()->with('success', 'Permissions updated.');
    }

    public function addSchedule(Request $request, Staff $staff)
    {
        $validated = $request->validate([
            'date' => 'required|date',
            'shift_start' => 'required',
            'shift_end' => 'required',
            'status' => 'required|in:scheduled,attended,absent,leave',
            'notes' => 'nullable|string',
        ]);

        $staff->schedules()->create($validated);
        return back()->with('success', 'Schedule added.');
    }

    public function saveFaceDescriptor(Request $request, Staff $staff)
    {
        $company = app()->bound('current_company') ? app('current_company') : null;
        if (!$company || !$company->hasFeature('face_id_attendance')) {
            return response()->json(['success' => false, 'message' => 'Face ID Attendance is not available on your current plan.'], 403);
        }

        $request->validate(['descriptor' => 'required|array|min:100']);

        $staff->update([
            'face_descriptor'  => $request->descriptor,
            'face_enrolled_at' => now(),
        ]);

        return response()->json(['success' => true]);
    }

    public function clearFaceDescriptor(Staff $staff)
    {
        $company = app()->bound('current_company') ? app('current_company') : null;
        if (!$company || !$company->hasFeature('face_id_attendance')) {
            abort(403, 'Face ID Attendance is not available on your current plan.');
        }

        $staff->update(['face_descriptor' => null, 'face_enrolled_at' => null]);
        return back()->with('success', 'Face data cleared for ' . $staff->user->name . '.');
    }
}
