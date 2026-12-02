<?php

namespace App\Services;

use App\Models\Company;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class CompanyDatabaseManager
{
    public function configureCompanyConnection(Company $company): void
    {
        Config::set('database.connections.company', [
            'driver' => 'mysql',
            'host' => $company->db_host ?? '127.0.0.1',
            'port' => $company->db_port ?? '3306',
            'database' => $company->db_database,
            'username' => $company->db_username,
            'password' => $company->db_password,
            'charset' => 'utf8mb4',
            'collation' => 'utf8mb4_unicode_ci',
            'prefix' => '',
            'prefix_indexes' => true,
            'strict' => true,
            'engine' => null,
        ]);

        DB::purge('company');
    }

    public function createCompanyDatabase(Company $company): bool
    {
        try {
            $host = '%';
            DB::statement("CREATE DATABASE IF NOT EXISTS `{$company->db_database}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
            // Use CREATE USER IF NOT EXISTS then ALTER so re-provisioning works
            // even if the user was partially created in a previous attempt.
            DB::statement("CREATE USER IF NOT EXISTS '{$company->db_username}'@'{$host}' IDENTIFIED BY '{$company->db_password}'");
            DB::statement("ALTER USER '{$company->db_username}'@'{$host}' IDENTIFIED BY '{$company->db_password}'");
            DB::statement("GRANT ALL PRIVILEGES ON `{$company->db_database}`.* TO '{$company->db_username}'@'{$host}'");
            DB::statement("FLUSH PRIVILEGES");
            return true;
        } catch (\Exception $e) {
            Log::error('Failed to create company database: ' . $e->getMessage());
            return false;
        }
    }

    public function runCompanyMigrations(Company $company): void
    {
        $this->configureCompanyConnection($company);
        Artisan::call('migrate', [
            '--database' => 'company',
            '--path'     => database_path('migrations/company'),
            '--realpath' => true,
            '--force'    => true,
        ]);
    }

    public function dropCompanyDatabase(Company $company): void
    {
        if ($company->db_database) {
            DB::statement("DROP DATABASE IF EXISTS `{$company->db_database}`");
        }
        if ($company->db_username) {
            DB::statement("DROP USER IF EXISTS '{$company->db_username}'@'%'");
            DB::statement("FLUSH PRIVILEGES");
        }
    }

    public function generateCredentials(string $slug): array
    {
        return [
            'db_database' => 'hotelcms_company_' . Str::slug($slug, '_'),
            'db_username' => 'hcms_' . Str::random(10),
            'db_password' => Str::random(20),
            'db_host' => '127.0.0.1',
            'db_port' => '3306',
        ];
    }
}
