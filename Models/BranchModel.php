<?php

namespace App\Models;

use App\Services\TenantContext;
use Illuminate\Database\Eloquent\Model;

/**
 * Base class for all models that live in a branch database.
 * Connection is resolved dynamically via TenantContext so there is no
 * shared 'branch' connection string that can be accidentally stale.
 */
abstract class BranchModel extends Model
{
    public function getConnectionName(): string
    {
        return app(TenantContext::class)->getBranchConnection();
    }

    /**
     * Called by SubstituteBindings (route model binding) BEFORE SetBranchDatabase
     * middleware runs. Ensure the branch connection is configured first.
     */
    public function resolveRouteBinding($value, $field = null): ?self
    {
        $this->ensureBranchConnection();
        return parent::resolveRouteBinding($value, $field);
    }

    protected function ensureBranchConnection(): void
    {
        $tenantContext = app(TenantContext::class);

        // If already set to a specific branch (not the default fallback), skip.
        if ($tenantContext->getBranchConnection() !== 'branch') {
            return;
        }

        $user = auth()->user();
        if (!$user) {
            return;
        }

        $branchId = $user->branch_id ?? session('active_branch_id');
        if (!$branchId) {
            return;
        }

        $branch = \App\Models\Branch::on('mysql')->find($branchId);
        if ($branch && $branch->db_database) {
            app(\App\Services\BranchDatabaseManager::class)->configureBranchConnection($branch);
        }
    }
}
