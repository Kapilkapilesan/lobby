<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\HousekeepingTask;
use App\Models\HousekeepingTaskItem;
use App\Models\HousekeepingTaskTemplate;
use App\Models\Room;
use App\Models\Staff;
use App\Models\User;
use App\Services\SmsService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;

class HousekeepingController extends Controller
{
    public function index(Request $request)
    {
        $query = HousekeepingTask::with(['room', 'assignedTo', 'confirmedBy'])
            ->withCount([
                'items',
                'items as completed_items_count' => fn($q) => $q->where('is_completed', true),
            ]);

        if ($request->status) {
            $query->where('status', $request->status);
        }
        if ($request->priority) {
            $query->where('priority', $request->priority);
        }
        if ($request->room_id) {
            $query->where('room_id', $request->room_id);
        }

        $tasks     = $query->latest()->paginate(20);
        $templates = HousekeepingTaskTemplate::orderBy('sort_order')->orderBy('name')->get();
        $rooms     = Room::orderBy('room_number')->get();

        $pendingConfirmation = HousekeepingTask::where('status', 'completed')->count();

        return view('admin.housekeeping.index', compact('tasks', 'templates', 'rooms', 'pendingConfirmation'));
    }

    public function create()
    {
        $rooms     = Room::orderBy('room_number')->get();
        $staff     = User::whereIn('role', ['staff', 'branch_staff'])->get();
        $templates = HousekeepingTaskTemplate::active()->get();
        return view('admin.housekeeping.create', compact('rooms', 'staff', 'templates'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'room_id'       => ['required', Rule::exists($this->branchConn() . '.rooms', 'id')],
            'title'         => 'required|string|max:255',
            'assigned_to'   => 'nullable|exists:users,id',
            'priority'      => 'required|in:low,normal,high',
            'notes'         => 'nullable|string',
            'scheduled_at'  => 'required|date',
            'template_ids'  => 'nullable|array',
            'template_ids.*'=> 'integer',
            'custom_items'  => 'nullable|array',
            'custom_items.*'=> 'string|max:255',
        ]);

        $task = HousekeepingTask::create([
            'branch_id'    => $request->get('current_branch'),
            'room_id'      => $validated['room_id'],
            'title'        => $validated['title'],
            'assigned_to'  => $validated['assigned_to'] ?? null,
            'priority'     => $validated['priority'],
            'notes'        => $validated['notes'] ?? null,
            'scheduled_at' => $validated['scheduled_at'],
            'status'       => 'pending',
        ]);

        // Add checklist items from selected templates
        $sort = 0;
        foreach ($request->input('template_ids', []) as $tmplId) {
            $tmpl = HousekeepingTaskTemplate::find($tmplId);
            if ($tmpl) {
                HousekeepingTaskItem::create([
                    'task_id'     => $task->id,
                    'template_id' => $tmpl->id,
                    'title'       => $tmpl->name,
                    'sort_order'  => $sort++,
                ]);
            }
        }

        // Add custom checklist items
        foreach ($request->input('custom_items', []) as $label) {
            if (trim($label)) {
                HousekeepingTaskItem::create([
                    'task_id'    => $task->id,
                    'title'      => trim($label),
                    'sort_order' => $sort++,
                ]);
            }
        }

        $this->sendTaskCreatedSms($task, $request->get('current_branch'));

        return redirect()->route('admin.housekeeping.show', $task)->with('success', 'Task created.');
    }

    public function show(HousekeepingTask $housekeepingTask)
    {
        $housekeepingTask->load(['room', 'assignedTo', 'confirmedBy', 'booking.customer', 'items.completedBy']);
        $staff = User::whereIn('role', ['staff', 'branch_staff'])->get();
        return view('admin.housekeeping.show', compact('housekeepingTask', 'staff'));
    }

    public function edit(HousekeepingTask $housekeepingTask)
    {
        $housekeepingTask->load('items');
        $rooms = Room::orderBy('room_number')->get();
        $staff = User::whereIn('role', ['staff', 'branch_staff'])->get();
        return view('admin.housekeeping.edit', compact('housekeepingTask', 'rooms', 'staff'));
    }

    public function update(Request $request, HousekeepingTask $housekeepingTask)
    {
        $validated = $request->validate([
            'assigned_to'  => 'nullable|exists:users,id',
            'status'       => 'required|in:pending,in_progress,completed,confirmed',
            'priority'     => 'required|in:low,normal,high',
            'notes'        => 'nullable|string',
            'scheduled_at' => 'required|date',
        ]);

        if ($validated['status'] === 'completed' && !$housekeepingTask->completed_at) {
            $validated['completed_at'] = now();
        }

        if ($validated['status'] === 'confirmed') {
            unset($validated['status']);
        }

        $housekeepingTask->update($validated);
        return redirect()->route('admin.housekeeping.index')->with('success', 'Task updated.');
    }

    public function destroy(HousekeepingTask $housekeepingTask)
    {
        $housekeepingTask->delete();
        return redirect()->route('admin.housekeeping.index')->with('success', 'Task deleted.');
    }

    public function assign(Request $request, HousekeepingTask $housekeepingTask)
    {
        $request->validate(['assigned_to' => 'required|exists:users,id']);
        $housekeepingTask->update([
            'assigned_to' => $request->assigned_to,
            'status'      => $housekeepingTask->status === 'pending' ? 'in_progress' : $housekeepingTask->status,
        ]);
        return back()->with('success', 'Task assigned.');
    }

    /** Save checklist item states (check/uncheck). */
    public function saveChecklist(Request $request, HousekeepingTask $housekeepingTask)
    {
        if (in_array($housekeepingTask->status, ['confirmed'])) {
            return back()->with('error', 'This task is already confirmed and cannot be edited.');
        }

        $completedIds = $request->input('completed_items', []);
        $user = Auth::user();

        foreach ($housekeepingTask->items as $item) {
            $isDone = in_array($item->id, $completedIds);
            $item->update([
                'is_completed' => $isDone,
                'completed_at' => $isDone ? ($item->completed_at ?? now()) : null,
                'completed_by' => $isDone ? ($item->completed_by ?? $user->id) : null,
            ]);
        }

        // Auto-update task status
        $allDone = $housekeepingTask->fresh()->allItemsCompleted();
        if ($housekeepingTask->status === 'pending') {
            $housekeepingTask->update(['status' => 'in_progress']);
        }

        return back()->with('success', 'Checklist saved.');
    }

    /** Staff submits the task for manager confirmation. */
    public function submitTask(HousekeepingTask $housekeepingTask)
    {
        if (in_array($housekeepingTask->status, ['completed', 'confirmed'])) {
            return back()->with('error', 'Task is already submitted.');
        }

        $housekeepingTask->load('items');

        if ($housekeepingTask->items->isNotEmpty() && !$housekeepingTask->allItemsCompleted()) {
            return back()->with('error', 'Please complete all checklist items before submitting.');
        }

        $housekeepingTask->update([
            'status'       => 'completed',
            'completed_at' => now(),
        ]);

        $this->sendTaskCompletedSms($housekeepingTask);

        return back()->with('success', 'Task submitted for manager confirmation.');
    }

    public function confirm(HousekeepingTask $housekeepingTask)
    {
        $user = Auth::user();
        if (!$user->isAdminOrManager()) {
            return back()->with('error', 'Only managers or admins can confirm tasks.');
        }

        if (!in_array($housekeepingTask->status, ['completed', 'confirmed'])) {
            return back()->with('error', 'Task must be submitted before it can be confirmed.');
        }

        $housekeepingTask->update([
            'status'       => 'confirmed',
            'confirmed_at' => now(),
            'confirmed_by' => $user->id,
        ]);

        // If all tasks for this room are confirmed, mark room available
        $room = $housekeepingTask->room;
        if ($room && $room->status === 'housekeeping') {
            $pending = HousekeepingTask::where('room_id', $room->id)
                ->whereNotIn('status', ['confirmed'])
                ->count();

            if ($pending === 0) {
                $room->update(['status' => 'available']);
                return back()->with('success', 'Task confirmed. All tasks done — room is now available.');
            }
        }

        return back()->with('success', 'Task confirmed.');
    }

    // ── Task Template CRUD ────────────────────────────────────────────────────

    public function storeTemplate(Request $request)
    {
        $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'sort_order'  => 'nullable|integer|min:0',
        ]);

        HousekeepingTaskTemplate::create([
            'name'        => $request->name,
            'description' => $request->description,
            'sort_order'  => $request->sort_order ?? 0,
            'is_active'   => true,
        ]);

        return back()->with('success', 'Task template added.');
    }

    public function updateTemplate(Request $request, HousekeepingTaskTemplate $template)
    {
        $request->validate([
            'name'        => 'required|string|max:255',
            'description' => 'nullable|string',
            'sort_order'  => 'nullable|integer|min:0',
            'is_active'   => 'boolean',
        ]);

        $template->update([
            'name'        => $request->name,
            'description' => $request->description,
            'sort_order'  => $request->sort_order ?? 0,
            'is_active'   => $request->boolean('is_active', true),
        ]);

        return back()->with('success', 'Template updated.');
    }

    public function destroyTemplate(HousekeepingTaskTemplate $template)
    {
        $template->delete();
        return back()->with('success', 'Template deleted.');
    }

    // ── SMS Helpers ───────────────────────────────────────────────────────────

    /**
     * Send an SMS to every active housekeeping staff member when a new task is created.
     */
    private function sendTaskCreatedSms(HousekeepingTask $task, mixed $branchContext): void
    {
        try {
            $branch = $branchContext instanceof Branch ? $branchContext : Branch::find($branchContext);
            if (!$branch) return;

            $sms = SmsService::forBranch($branch);
            if (!$sms->isEnabled()) return;

            $task->load('room');
            $roomNumber   = $task->room?->room_number ?? 'N/A';
            $scheduledAt  = $task->scheduled_at?->format('d M Y H:i') ?? 'N/A';
            $priority     = ucfirst($task->priority);

            $staffList = Staff::where('department', 'housekeeping')
                ->where('status', 'active')
                ->with('user')
                ->get();

            foreach ($staffList as $staff) {
                if (empty($staff->user?->phone)) continue;
                $sms->sendHousekeepingTaskCreated(
                    $staff->user->phone,
                    $staff->user->name,
                    $task->title,
                    $roomNumber,
                    $priority,
                    $scheduledAt,
                    $branch->name,
                );
            }
        } catch (\Throwable) {
            // Never let SMS failure break the main flow
        }
    }

    /**
     * Send an SMS to the Chat Order Alert numbers when a housekeeping task is completed.
     */
    private function sendTaskCompletedSms(HousekeepingTask $task): void
    {
        try {
            $branch = Branch::find($task->branch_id);
            if (!$branch) return;

            $sms = SmsService::forBranch($branch);
            if (!$sms->isEnabled()) return;

            $chatNumbers = $sms->getSettings()->sms_chat_order_numbers ?? '';
            if (empty($chatNumbers)) return;

            $task->load(['room', 'assignedTo']);
            $roomNumber  = $task->room?->room_number ?? 'N/A';
            $completedBy = $task->assignedTo?->name ?? 'Staff';

            $numbers = array_filter(array_map('trim', explode(',', $chatNumbers)));

            foreach ($numbers as $number) {
                $sms->sendHousekeepingTaskCompleted(
                    $number,
                    $task->title,
                    $roomNumber,
                    $completedBy,
                    $branch->name,
                );
            }
        } catch (\Throwable) {
            // Never let SMS failure break the main flow
        }
    }
}
