<?php

namespace App\Console\Commands;

use App\Models\Branch;
use App\Services\BranchDatabaseManager;
use Illuminate\Console\Command;

class MigrateAllBranches extends Command
{
    protected $signature   = 'branches:migrate';
    protected $description = 'Run pending branch migrations on every branch database';

    public function handle(BranchDatabaseManager $dbManager): void
    {
        $branches = Branch::whereNotNull('db_database')->get();

        if ($branches->isEmpty()) {
            $this->info('No branches with a configured database found.');
            return;
        }

        foreach ($branches as $branch) {
            $this->line("Migrating branch: <comment>{$branch->name}</comment> ({$branch->db_database})");
            try {
                $output = trim($dbManager->runBranchMigrations($branch));
                $this->line($output ?: '  Nothing to migrate.');
            } catch (\Throwable $e) {
                $this->error("  Failed: {$e->getMessage()}");
            }
        }

        $this->info('Done.');
    }
}
