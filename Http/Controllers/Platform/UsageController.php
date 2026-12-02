<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\ApiUsageLog;
use App\Models\Company;
use Illuminate\Http\Request;

class UsageController extends Controller
{
    public function index(Request $request)
    {
        $month = $request->input('month', now()->format('Y-m'));

        // Validate format
        if (!preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = now()->format('Y-m');
        }

        [$year, $mon] = explode('-', $month);

        // Aggregate usage for the month grouped by company + service
        $rows = ApiUsageLog::whereYear('created_at', $year)
            ->whereMonth('created_at', $mon)
            ->selectRaw('company_id, service, SUM(cost_usd) as total_cost, SUM(input_tokens) as total_input, SUM(output_tokens) as total_output, SUM(cache_read_tokens) as total_cache_read, COUNT(*) as calls')
            ->groupBy('company_id', 'service')
            ->get();

        // All-time totals per company (for context)
        $allTime = ApiUsageLog::selectRaw('company_id, SUM(cost_usd) as total_cost')
            ->groupBy('company_id')
            ->pluck('total_cost', 'company_id');

        // Build a keyed map: [company_id => [service => aggregate]]
        $usageByCompany = [];
        foreach ($rows as $row) {
            $usageByCompany[$row->company_id][$row->service] = $row;
        }

        $companies  = Company::orderBy('name')->get();
        $services   = ['room_chat', 'dynamic_pricing', 'id_scan', 'customer_scan', 'self_checkin'];

        // Month picker options: last 12 months
        $monthOptions = [];
        for ($i = 0; $i < 12; $i++) {
            $d = now()->subMonths($i);
            $monthOptions[] = [
                'value' => $d->format('Y-m'),
                'label' => $d->format('F Y'),
            ];
        }

        $monthTotal = $rows->sum('total_cost');

        return view('platform.usage.index', compact(
            'companies', 'usageByCompany', 'allTime', 'services',
            'month', 'monthOptions', 'monthTotal'
        ));
    }
}
