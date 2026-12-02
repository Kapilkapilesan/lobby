<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Staff;
use App\Models\StaffTask;
use App\Models\StaffTaskLog;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class StaffTaskController extends Controller
{
    /**
     * Display the tasks board, daily checklist, weekly summary, and assignment manager.
     */
    public function index(Request $request)
    {
        $dateStr = $request->input('date', today()->toDateString());
        try {
            $selectedDate = Carbon::parse($dateStr);
        } catch (\Throwable) {
            $selectedDate = Carbon::today();
            $dateStr = $selectedDate->toDateString();
        }

        $activeTab = $request->input('tab', 'daily'); // 'daily', 'weekly', 'manage'
        $staffFilter = $request->input('staff_id');
        $categoryFilter = $request->input('category');
        $statusFilter = $request->input('status');

        // All active staff for dropdowns
        $staffMembers = Staff::with('user')
            ->where('status', 'active')
            ->get()
            ->sortBy(fn($s) => $s->user?->name ?? '');

        // Predefined & existing categories
        $existingCategories = StaffTask::whereNotNull('category')
            ->distinct()
            ->pluck('category')
            ->filter()
            ->values()
            ->all();

        $defaultCategories = ['Front Desk', 'Housekeeping', 'Maintenance', 'Kitchen', 'Security', 'General', 'Inventory'];
        $categories = array_values(array_unique(array_merge($defaultCategories, $existingCategories)));

        // ── Daily View & Metrics ─────────────────────────────────────────────
        $tasksQuery = StaffTask::with([
            'staff.user',
            'logs' => fn($q) => $q->whereDate('date', $dateStr),
        ])->where('is_active', true);

        if ($staffFilter) {
            $tasksQuery->where('staff_id', $staffFilter);
        }
        if ($categoryFilter) {
            $tasksQuery->where('category', $categoryFilter);
        }

        $allDayCandidates = $tasksQuery->orderBy('time_due')->get();

        // Filter tasks that actually run on the selected date
        $dailyTasks = $allDayCandidates->filter(fn(StaffTask $task) => $task->runsOnDate($selectedDate))->values();

        // Calculate summary metrics for the selected date
        $totalDaily = $dailyTasks->count();
        $completedDaily = $dailyTasks->filter(fn($t) => $t->statusOnDate($dateStr) === 'completed')->count();
        $inProgressDaily = $dailyTasks->filter(fn($t) => $t->statusOnDate($dateStr) === 'in_progress')->count();
        $pendingDaily = $dailyTasks->filter(fn($t) => $t->statusOnDate($dateStr) === 'pending')->count();
        $skippedDaily = $dailyTasks->filter(fn($t) => $t->statusOnDate($dateStr) === 'skipped')->count();
        $dailyRate = $totalDaily > 0 ? round(($completedDaily / $totalDaily) * 100) : 0;

        // Apply status filter if provided
        $filteredDailyTasks = $dailyTasks;
        if ($statusFilter) {
            $filteredDailyTasks = $dailyTasks->filter(fn($t) => $t->statusOnDate($dateStr) === $statusFilter)->values();
        }

        // Group daily tasks by staff member
        $groupedDailyTasks = $filteredDailyTasks->groupBy('staff_id');

        // ── Weekly Summary View ──────────────────────────────────────────────
        $weekStart = $selectedDate->copy()->startOfWeek(Carbon::MONDAY);
        $weekEnd   = $weekStart->copy()->endOfWeek(Carbon::SUNDAY);
        $weekDays = [];
        for ($i = 0; $i < 7; $i++) {
            $d = $weekStart->copy()->addDays($i);
            $weekDays[] = [
                'date'       => $d->format('Y-m-d'),
                'day_name'   => $d->format('D'),
                'day_number' => $d->format('d'),
                'full_date'  => $d->format('M d, Y'),
                'is_today'   => $d->isToday(),
                'carbon'     => $d,
            ];
        }

        $weeklyStaffSummary = [];
        if ($activeTab === 'weekly') {
            // Get all tasks running throughout the week
            $weeklyTasksQuery = StaffTask::with(['staff.user', 'logs' => function ($q) use ($weekStart) {
                $q->whereBetween('date', [$weekStart->format('Y-m-d'), $weekStart->copy()->endOfWeek(Carbon::SUNDAY)->format('Y-m-d')]);
            }])->where('is_active', true);

            if ($staffFilter) {
                $weeklyTasksQuery->where('staff_id', $staffFilter);
            }
            if ($categoryFilter) {
                $weeklyTasksQuery->where('category', $categoryFilter);
            }

            $weeklyTasks = $weeklyTasksQuery->get();

            // Group by staff member
            $staffGroups = $weeklyTasks->groupBy('staff_id');

            foreach ($staffMembers as $staff) {
                if ($staffFilter && $staff->id != $staffFilter) {
                    continue;
                }

                $staffTasks = $staffGroups->get($staff->id, collect());
                $daysData = [];
                $staffWeekTotal = 0;
                $staffWeekCompleted = 0;

                foreach ($weekDays as $wDay) {
                    $wDateStr = $wDay['date'];
                    $runningOnDay = $staffTasks->filter(fn($t) => $t->runsOnDate($wDay['carbon']));
                    $dayTotal = $runningOnDay->count();
                    $dayCompleted = $runningOnDay->filter(fn($t) => $t->statusOnDate($wDateStr) === 'completed')->count();
                    $dayInProgress = $runningOnDay->filter(fn($t) => $t->statusOnDate($wDateStr) === 'in_progress')->count();

                    $staffWeekTotal += $dayTotal;
                    $staffWeekCompleted += $dayCompleted;

                    $daysData[$wDateStr] = [
                        'total'       => $dayTotal,
                        'completed'   => $dayCompleted,
                        'in_progress' => $dayInProgress,
                        'pending'     => $dayTotal - $dayCompleted - $dayInProgress,
                        'rate'        => $dayTotal > 0 ? round(($dayCompleted / $dayTotal) * 100) : 0,
                    ];
                }

                if ($staffWeekTotal > 0 || $staffFilter) {
                    $weeklyStaffSummary[] = [
                        'staff'           => $staff,
                        'days'            => $daysData,
                        'week_total'      => $staffWeekTotal,
                        'week_completed'  => $staffWeekCompleted,
                        'week_rate'       => $staffWeekTotal > 0 ? round(($staffWeekCompleted / $staffWeekTotal) * 100) : 0,
                    ];
                }
            }
        }

        // ── Manage Tab (All configured task definitions) ─────────────────────
        $allTasks = collect();
        if ($activeTab === 'manage') {
            $manageQuery = StaffTask::with(['staff.user', 'creator'])->latest();
            if ($staffFilter) {
                $manageQuery->where('staff_id', $staffFilter);
            }
            if ($categoryFilter) {
                $manageQuery->where('category', $categoryFilter);
            }
            $allTasks = $manageQuery->paginate(20)->withQueryString();
        }

        return view('admin.staff-tasks.index', compact(
            'selectedDate',
            'dateStr',
            'activeTab',
            'staffFilter',
            'categoryFilter',
            'statusFilter',
            'staffMembers',
            'categories',
            'groupedDailyTasks',
            'dailyTasks',
            'totalDaily',
            'completedDaily',
            'inProgressDaily',
            'pendingDaily',
            'skippedDaily',
            'dailyRate',
            'weekStart',
            'weekEnd',
            'weekDays',
            'weeklyStaffSummary',
            'allTasks'
        ));
    }

    /**
     * Store new task assignments.
     */
    public function store(Request $request)
    {
        $validated = $request->validate([
            'staff_id'      => 'required|integer',
            'title'         => 'required|string|max:255',
            'description'   => 'nullable|string',
            'category'      => 'nullable|string|max:50',
            'priority'      => 'required|in:low,medium,high,urgent',
            'time_due'      => 'nullable|string|max:20',
            'shift'         => 'nullable|string|max:50',
            'is_recurring'  => 'nullable|boolean',
            'days_of_week'  => 'nullable|array',
            'specific_date' => 'nullable|date',
            'batch_titles'  => 'nullable|string', // Support assigning multiple tasks at once separated by newlines
        ]);

        $isRecurring = $request->boolean('is_recurring', true);
        $daysOfWeek = $request->input('days_of_week', []);

        if ($isRecurring && empty($daysOfWeek)) {
            // Default to all 7 days if none selected for recurring
            $daysOfWeek = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        }

        // Check if multiple tasks are entered via batch_titles (one per line)
        $batchTitles = array_filter(array_map('trim', explode("\n", $request->input('batch_titles', ''))));
        $titlesToCreate = !empty($batchTitles) ? $batchTitles : [$validated['title']];

        $createdCount = 0;
        foreach ($titlesToCreate as $taskTitle) {
            if (empty($taskTitle)) continue;

            StaffTask::create([
                'staff_id'      => $validated['staff_id'],
                'title'         => $taskTitle,
                'description'   => $validated['description'] ?? null,
                'category'      => $validated['category'] ?: 'General',
                'priority'      => $validated['priority'],
                'time_due'      => !empty($validated['time_due']) ? $validated['time_due'] : null,
                'shift'         => $validated['shift'] ?? null,
                'is_recurring'  => $isRecurring,
                'days_of_week'  => $isRecurring ? $daysOfWeek : null,
                'specific_date' => !$isRecurring ? $validated['specific_date'] : null,
                'is_active'     => true,
                'created_by'    => Auth::id(),
            ]);
            $createdCount++;
        }

        $msg = $createdCount > 1
            ? "{$createdCount} tasks assigned successfully."
            : 'Task assigned successfully.';

        return redirect()->route('admin.staff-tasks.index', [
            'tab'      => 'daily',
            'date'     => $request->input('redirect_date', today()->toDateString()),
            'staff_id' => $validated['staff_id'],
        ])->with('success', $msg);
    }

    /**
     * Update an existing task assignment.
     */
    public function update(Request $request, StaffTask $staffTask)
    {
        $validated = $request->validate([
            'staff_id'      => 'required|integer',
            'title'         => 'required|string|max:255',
            'description'   => 'nullable|string',
            'category'      => 'nullable|string|max:50',
            'priority'      => 'required|in:low,medium,high,urgent',
            'time_due'      => 'nullable|string|max:20',
            'shift'         => 'nullable|string|max:50',
            'is_recurring'  => 'nullable|boolean',
            'days_of_week'  => 'nullable|array',
            'specific_date' => 'nullable|date',
            'is_active'     => 'nullable|boolean',
        ]);

        $isRecurring = $request->boolean('is_recurring', true);
        $daysOfWeek = $request->input('days_of_week', []);

        if ($isRecurring && empty($daysOfWeek)) {
            $daysOfWeek = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];
        }

        $staffTask->update([
            'staff_id'      => $validated['staff_id'],
            'title'         => $validated['title'],
            'description'   => $validated['description'] ?? null,
            'category'      => $validated['category'] ?: 'General',
            'priority'      => $validated['priority'],
            'time_due'      => !empty($validated['time_due']) ? $validated['time_due'] : null,
            'shift'         => $validated['shift'] ?? null,
            'is_recurring'  => $isRecurring,
            'days_of_week'  => $isRecurring ? $daysOfWeek : null,
            'specific_date' => !$isRecurring ? $validated['specific_date'] : null,
            'is_active'     => $request->boolean('is_active', true),
        ]);

        return back()->with('success', 'Task updated successfully.');
    }

    /**
     * Delete a task assignment.
     */
    public function destroy(StaffTask $staffTask)
    {
        $staffTask->delete();
        return back()->with('success', 'Task assignment deleted.');
    }

    /**
     * Toggle pause / active state of a recurring task.
     */
    public function toggleActive(StaffTask $staffTask)
    {
        $staffTask->update(['is_active' => !$staffTask->is_active]);

        $statusText = $staffTask->is_active ? 'resumed' : 'paused';
        return back()->with('success', "Task \"{$staffTask->title}\" {$statusText}.");
    }

    /**
     * Update task status for a specific date (used by staff when marking task completed or in progress).
     */
    public function updateStatus(Request $request, StaffTask $staffTask)
    {
        $validated = $request->validate([
            'date'   => 'required|date',
            'status' => 'required|in:pending,in_progress,completed,skipped',
            'notes'  => 'nullable|string|max:500',
        ]);

        $date = Carbon::parse($validated['date'])->format('Y-m-d');
        $status = $validated['status'];
        $user = Auth::user();

        $log = StaffTaskLog::updateOrCreate(
            [
                'staff_task_id' => $staffTask->id,
                'date'          => $date,
            ],
            [
                'staff_id'     => $staffTask->staff_id,
                'status'       => $status,
                'notes'        => $validated['notes'] ?? null,
                'completed_at' => $status === 'completed' ? now() : null,
                'completed_by' => $status === 'completed' ? $user->id : null,
            ]
        );

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success'           => true,
                'task_id'           => $staffTask->id,
                'status'            => $status,
                'status_label'      => ucfirst(str_replace('_', ' ', $status)),
                'date'              => $date,
                'completed_at'      => $log->completed_at?->format('h:i A'),
                'completed_by_name' => $user->name,
                'notes'             => $log->notes,
            ]);
        }

        return back()->with('success', "Task status updated to {$status}.");
    }
}
