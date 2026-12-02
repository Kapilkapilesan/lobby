<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Models\StaffAttendance;
use App\Services\BranchDatabaseManager;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

class AutoClockOutStaff extends Command
{
    protected $signature   = 'staff:auto-clockout {--hours=12 : Max shift length before auto clock-out}';
    protected $description = 'Auto clock-out staff who forgot to punch out after the maximum shift hours.';

    public function handle(): void
    {
        $maxHours = (int) $this->option('hours');
        $cutoff   = now()->subHours($maxHours);

        $branches = Branch::whereNotNull('db_database')->get();

        foreach ($branches as $branch) {
            try {
                $this->runForBranch($branch, $cutoff);
            } catch (\Exception $e) {
                $this->error("Branch {$branch->name}: " . $e->getMessage());
            }
        }
    }

    private function runForBranch(Branch $branch, Carbon $cutoff): void
    {
        // Point 'branch' connection at this branch's DB
        Config::set('database.connections.branch', [
            'driver'      => 'mysql',
            'host'        => $branch->db_host ?? '127.0.0.1',
            'port'        => $branch->db_port ?? '3306',
            'database'    => $branch->db_database,
            'username'    => $branch->db_username,
            'password'    => $branch->db_password,
            'charset'     => 'utf8mb4',
            'collation'   => 'utf8mb4_unicode_ci',
            'prefix'      => '',
            'strict'      => true,
            'engine'      => null,
        ]);
        DB::purge('branch');

        $open = DB::connection('branch')
            ->table('staff_attendance')
            ->whereNull('punch_out')
            ->where('punch_in', '<=', $cutoff)
            ->get();

        foreach ($open as $row) {
            $punchIn  = Carbon::parse($row->punch_in);
            // Clock out at exactly max-hours after punch-in
            $punchOut = $punchIn->copy()->addHours((int) $this->option('hours'));
            $minutes  = (int) $punchIn->diffInMinutes($punchOut);

            DB::connection('branch')
                ->table('staff_attendance')
                ->where('id', $row->id)
                ->update([
                    'punch_out'        => $punchOut,
                    'duration_minutes' => $minutes,
                    'status'           => 'auto_closed',
                    'notes'            => 'Auto clocked-out by system after ' . $this->option('hours') . ' hours.',
                    'updated_at'       => now(),
                ]);

            $this->line("  [{$branch->name}] Closed attendance #{$row->id} (staff #{$row->staff_id}) — punched in at {$punchIn->format('M d H:i')}");
        }

        if ($open->isEmpty()) {
            $this->line("  [{$branch->name}] No open shifts to close.");
        }
    }
}
