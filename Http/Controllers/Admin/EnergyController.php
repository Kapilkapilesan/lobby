<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\EnergyLog;
use App\Models\Room;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Carbon\Carbon;

class EnergyController extends Controller
{
    public function index(Request $request)
    {
        $query = EnergyLog::with(['branch', 'room']);

        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->meter_type) {
            $query->where('device_type', $request->meter_type);
        }
        if ($request->date_from) {
            $query->whereDate('date', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('date', '<=', $request->date_to);
        }

        $logs = $query->latest('date')->paginate(20);
        $branches = Branch::where('status', 'active')->get();

        // Analytics
        $totalByType = EnergyLog::selectRaw('device_type, SUM(reading) as total, unit')
            ->when($request->branch_id, fn($q) => $q->where('branch_id', $request->branch_id))
            ->groupBy('device_type', 'unit')
            ->get();

        return view('admin.energy.index', compact('logs', 'branches', 'totalByType'));
    }

    public function create()
    {
        $branches = Branch::where('status', 'active')->get();
        return view('admin.energy.create', compact('branches'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'branch_id'   => 'required|exists:branches,id',
            'device_type' => 'required|in:electricity,water',
            'reading'     => 'required|numeric|min:0',
            'date'        => 'required|date',
            'notes'       => 'nullable|string',
        ]);

        $validated['unit'] = $validated['device_type'] === 'electricity' ? 'kwh' : 'm3';

        EnergyLog::create($validated);
        return redirect()->route('admin.energy.index')->with('success', 'Energy log added.');
    }

    public function show(EnergyLog $energyLog)
    {
        $energyLog->load(['branch', 'room']);
        return view('admin.energy.show', compact('energyLog'));
    }

    public function edit(EnergyLog $energyLog)
    {
        $branches = Branch::where('status', 'active')->get();
        $rooms = Room::with('branch')->get();
        return view('admin.energy.edit', compact('energyLog', 'branches', 'rooms'));
    }

    public function update(Request $request, EnergyLog $energyLog)
    {
        $validated = $request->validate([
            'device_type' => 'required|in:electricity,water',
            'reading'     => 'required|numeric|min:0',
            'date'        => 'required|date',
            'notes'       => 'nullable|string',
        ]);

        $validated['unit'] = $validated['device_type'] === 'electricity' ? 'kwh' : 'm3';

        $energyLog->update($validated);
        return redirect()->route('admin.energy.index')->with('success', 'Energy log updated.');
    }

    public function destroy(EnergyLog $energyLog)
    {
        $energyLog->delete();
        return redirect()->route('admin.energy.index')->with('success', 'Energy log deleted.');
    }

    public function analytics(Request $request)
    {
        $startDate = $request->start_date ? Carbon::parse($request->start_date) : Carbon::now()->startOfMonth();
        $endDate = $request->end_date ? Carbon::parse($request->end_date) : Carbon::now()->endOfMonth();
        $branchId = $request->branch_id;

        $dailyUsage = EnergyLog::selectRaw('date, device_type, SUM(reading) as total')
            ->whereBetween('date', [$startDate, $endDate])
            ->when($branchId, fn($q) => $q->where('branch_id', $branchId))
            ->groupBy('date', 'device_type')
            ->orderBy('date')
            ->get();

        $branches = Branch::where('status', 'active')->get();

        return view('admin.energy.analytics', compact('dailyUsage', 'branches', 'startDate', 'endDate'));
    }
}
