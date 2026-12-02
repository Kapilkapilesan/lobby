<?php

namespace App\Http\Middleware;

use App\Services\BranchDatabaseManager;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class SetBranchDatabase
{
    public function __construct(private BranchDatabaseManager $manager) {}

    public function handle(Request $request, Closure $next)
    {
        if (!Auth::check()) {
            return $next($request);
        }

        $user = Auth::user();
        $company = app('current_company');

        if ($company) {
            // Company context: resolve branch from user's branch_id or session
            $branchId = $user->branch_id ?? $request->session()->get('active_branch_id');
            if ($branchId) {
                $branch = \App\Models\Branch::on('mysql')
                    ->where('id', $branchId)
                    ->where('company_id', $company->id)
                    ->first();
                if ($branch) {
                    $this->manager->configureBranchConnection($branch);
                    $request->merge(['current_branch' => $branch]);
                } else {
                    // Branch doesn't belong to this company — clear the session
                    $request->session()->forget('active_branch_id');
                }
            }
        } else {
            // Platform admin context (no subdomain)
            if ($user->role === 'super_admin') {
                $branchId = $request->session()->get('active_branch_id') ?? $request->get('branch_id');
                if ($branchId) {
                    $branch = \App\Models\Branch::on('mysql')->find($branchId);
                    if ($branch) {
                        $this->manager->configureBranchConnection($branch);
                        $request->session()->put('active_branch_id', $branch->id);
                        $request->merge(['current_branch' => $branch]);
                    }
                }
            } elseif ($user->branch_id) {
                $branch = \App\Models\Branch::on('mysql')->find($user->branch_id);
                if ($branch) {
                    $this->manager->configureBranchConnection($branch);
                    $request->merge(['current_branch' => $branch]);
                }
            }
        }

        return $next($request);
    }
}
