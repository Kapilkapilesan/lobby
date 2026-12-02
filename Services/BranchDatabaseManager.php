<?php

namespace App\Services;

use App\Models\Branch;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;

class BranchDatabaseManager
{
    public function __construct(private TenantContext $tenantContext) {}

    /**
     * Configure a unique named connection for this branch and tell TenantContext
     * about it. Models use TenantContext::getBranchConnection() dynamically so
     * there is no shared 'branch' connection to purge/race.
     */
    public function configureBranchConnection(Branch $branch): void
    {
        $connectionName = 'branch_' . $branch->id;

        Config::set("database.connections.{$connectionName}", [
            'driver'      => 'mysql',
            'host'        => $branch->db_host ?? '127.0.0.1',
            'port'        => $branch->db_port ?? '3306',
            'database'    => $branch->db_database,
            'username'    => $branch->db_username,
            'password'    => $branch->db_password,
            'charset'     => 'utf8mb4',
            'collation'   => 'utf8mb4_unicode_ci',
            'prefix'      => '',
            'prefix_indexes' => true,
            'strict'      => true,
            'engine'      => null,
        ]);

        // Register with TenantContext so BranchModel::getConnectionName() picks it up.
        $this->tenantContext->setBranchConnection($connectionName);
    }

    public function createBranchDatabase(Branch $branch): bool
    {
        try {
            $host = '%';
            DB::statement("CREATE DATABASE IF NOT EXISTS `{$branch->db_database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            DB::statement("CREATE USER IF NOT EXISTS '{$branch->db_username}'@'{$host}' IDENTIFIED BY '{$branch->db_password}'");
            DB::statement("ALTER USER '{$branch->db_username}'@'{$host}' IDENTIFIED BY '{$branch->db_password}'");
            DB::statement("GRANT ALL PRIVILEGES ON `{$branch->db_database}`.* TO '{$branch->db_username}'@'{$host}'");
            DB::statement("FLUSH PRIVILEGES");
            return true;
        } catch (\Exception $e) {
            \Log::error('Failed to create branch database: ' . $e->getMessage());
            return false;
        }
    }

    public function runBranchMigrations(Branch $branch): string
    {
        // For migrations we still use the shared 'branch' connection name
        // because artisan migrate --database=branch needs a stable name.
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
            'prefix_indexes' => true,
            'strict'      => true,
            'engine'      => null,
        ]);

        DB::purge('branch');

        Artisan::call('migrate', [
            '--database' => 'branch',
            '--path'     => database_path('migrations/branch'),
            '--realpath' => true,
            '--force'    => true,
        ]);

        return Artisan::output();
    }
}
