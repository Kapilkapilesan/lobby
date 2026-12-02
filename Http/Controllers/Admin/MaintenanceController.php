<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\MaintenanceRequest;
use App\Models\MaintenanceRequestUpdate;
use App\Models\Room;
use App\Models\User;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class MaintenanceController extends Controller
{
    public function index(Request $request)
    {
        $query = MaintenanceRequest::with(['branch', 'room', 'assignedTo', 'reportedBy']);

        if ($request->status) {
            $query->where('status', $request->status);
        }
        if ($request->priority) {
            $query->where('priority', $request->priority);
        }
        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }

        $requests = $query->latest()->paginate(15);
        $branches = Branch::where('status', 'active')->get();
        return view('admin.maintenance.index', compact('requests', 'branches'));
    }

    public function create()
    {
        $branches = Branch::where('status', 'active')->get();
        $rooms = Room::with('branch')->get();
        $staff = User::whereIn('role', ['staff', 'branch_staff'])->orderBy('name')->get();
        return view('admin.maintenance.create', compact('branches', 'rooms', 'staff'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'branch_id'   => 'required|exists:branches,id',
            'room_id'     => ['nullable', Rule::exists($this->branchConn() . '.rooms', 'id')],
            'location'    => 'nullable|string|max:255',
            'title'       => 'required|string|max:255',
            'description' => 'required|string',
            'priority'    => 'required|in:low,medium,high,urgent',
            'assigned_to' => 'nullable|exists:users,id',
        ]);

        $status = $validated['assigned_to'] ? 'assigned' : 'reported';

        $maintenance = MaintenanceRequest::create([
            ...$validated,
            'status'      => $status,
            'reported_by' => Auth::id(),
        ]);

        // Set room to maintenance if a room was linked
        if ($maintenance->room_id) {
            Room::find($maintenance->room_id)?->update(['status' => 'maintenance']);
        }

        // SMS the assigned staff member
        if ($validated['assigned_to']) {
            $this->sendAssignmentSms($maintenance);
        }

        return redirect()->route('admin.maintenance.index')->with('success', 'Maintenance request created.');
    }

    public function show(MaintenanceRequest $maintenanceRequest)
    {
        $maintenanceRequest->load(['branch', 'room', 'assignedTo', 'reportedBy', 'updates.user']);
        return view('admin.maintenance.show', compact('maintenanceRequest'));
    }

    public function edit(MaintenanceRequest $maintenanceRequest)
    {
        $branches = Branch::where('status', 'active')->get();
        $rooms = Room::with('branch')->get();
        $staff = User::whereIn('role', ['staff', 'branch_staff'])->orderBy('name')->get();
        return view('admin.maintenance.edit', compact('maintenanceRequest', 'branches', 'rooms', 'staff'));
    }

    public function update(Request $request, MaintenanceRequest $maintenanceRequest)
    {
        $validated = $request->validate([
            'title'        => 'required|string|max:255',
            'description'  => 'required|string',
            'priority'     => 'required|in:low,medium,high,urgent',
            'status'       => 'required|in:reported,assigned,in_progress,resolved,closed',
            'assigned_to'  => 'nullable|exists:users,id',
            'progress'     => 'nullable|integer|min:0|max:100',
            'needed_items' => 'nullable|string',
        ]);

        // Parse needed items from newline-separated textarea
        $neededItems = null;
        if (!empty($validated['needed_items'])) {
            $neededItems = array_values(array_filter(
                array_map('trim', explode("\n", $validated['needed_items']))
            ));
        }

        if ($validated['status'] === 'resolved' && !$maintenanceRequest->resolved_at) {
            $validated['resolved_at'] = now();
        }

        $previousAssignee = $maintenanceRequest->assigned_to;

        $maintenanceRequest->update([
            'title'        => $validated['title'],
            'description'  => $validated['description'],
            'priority'     => $validated['priority'],
            'status'       => $validated['status'],
            'assigned_to'  => $validated['assigned_to'],
            'progress'     => $validated['progress'] ?? $maintenanceRequest->progress,
            'needed_items' => $neededItems,
            'resolved_at'  => $validated['resolved_at'] ?? $maintenanceRequest->resolved_at,
        ]);

        // Send SMS if assigned_to changed to a new staff member
        if ($validated['assigned_to'] && $validated['assigned_to'] != $previousAssignee) {
            $maintenanceRequest->load('assignedTo');
            $this->sendAssignmentSms($maintenanceRequest);
        }

        return redirect()->route('admin.maintenance.show', $maintenanceRequest)->with('success', 'Request updated.');
    }

    public function complete(MaintenanceRequest $maintenanceRequest)
    {
        $maintenanceRequest->update([
            'status'      => 'resolved',
            'progress'    => 100,
            'resolved_at' => $maintenanceRequest->resolved_at ?? now(),
        ]);

        return back()->with('success', 'Maintenance request marked as resolved.');
    }

    public function destroy(MaintenanceRequest $maintenanceRequest)
    {
        $maintenanceRequest->delete();
        return redirect()->route('admin.maintenance.index')->with('success', 'Request deleted.');
    }

    public function assign(Request $request, MaintenanceRequest $maintenanceRequest)
    {
        $request->validate(['assigned_to' => 'required|exists:users,id']);
        $maintenanceRequest->update([
            'assigned_to' => $request->assigned_to,
            'status'      => 'assigned',
        ]);

        // Set room to maintenance status if applicable
        if ($maintenanceRequest->room_id) {
            Room::find($maintenanceRequest->room_id)?->update(['status' => 'maintenance']);
        }

        $maintenanceRequest->load('assignedTo');
        $this->sendAssignmentSms($maintenanceRequest);

        return back()->with('success', 'Request assigned.');
    }

    public function addUpdate(Request $request, MaintenanceRequest $maintenanceRequest)
    {
        $validated = $request->validate([
            'note'     => 'required|string|max:1000',
            'progress' => 'nullable|integer|min:0|max:100',
        ]);

        MaintenanceRequestUpdate::create([
            'maintenance_request_id' => $maintenanceRequest->id,
            'user_id'                => Auth::id(),
            'note'                   => $validated['note'],
            'progress'               => $validated['progress'] ?? null,
        ]);

        // Update the request's progress if a value was provided
        if (isset($validated['progress'])) {
            $maintenanceRequest->update(['progress' => $validated['progress']]);
        }

        return back()->with('success', 'Update added.');
    }

    private function sendAssignmentSms(MaintenanceRequest $maintenance): void
    {
        try {
            $branch = Branch::find($maintenance->branch_id);
            if (!$branch) return;

            $sms = SmsService::forBranch($branch);
            if (!$sms->isEnabled()) return;

            $staff = $maintenance->assignedTo ?? User::find($maintenance->assigned_to);
            if (!$staff || empty($staff->phone)) return;

            if ($maintenance->room_id && !$maintenance->relationLoaded('room')) {
                $maintenance->load('room');
            }

            $roomLabel = $maintenance->room_id
                ? 'Room ' . ($maintenance->room?->room_number ?? $maintenance->room_id)
                : null;
            $location = ($maintenance->location ?: null) ?? $roomLabel ?? 'N/A';

            $sms->sendMaintenanceAssignment(
                $staff->phone,
                $staff->name,
                $maintenance->title,
                ucfirst($maintenance->priority),
                $location,
                $branch->name,
            );
        } catch (\Throwable) {
            // Never let SMS failure break the main flow
        }
    }
}
