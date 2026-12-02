<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Plan;
use App\Models\Subscription;
use App\Services\BranchDatabaseManager;
use App\Services\CompanyDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class CompanyRegistrationController extends Controller
{
    public function __construct(
        private CompanyDatabaseManager $dbManager,
        private BranchDatabaseManager $branchManager,
    ) {}

    public function showForm()
    {
        $plans = Plan::where('is_active', true)->get();
        return view('auth.company-register', compact('plans'));
    }

    public function register(Request $request)
    {
        $validated = $request->validate([
            'company_name' => 'required|string|max:255',
            'your_name' => 'required|string|max:255',
            'email' => 'required|email|unique:companies,email',
            'password' => 'required|string|min:8|confirmed',
            'plan_id' => 'nullable|exists:plans,id',
        ]);

        // Generate slug from company name
        $slug = Str::slug($validated['company_name']);
        $originalSlug = $slug;
        $counter = 1;
        while (Company::where('slug', $slug)->exists()) {
            $slug = $originalSlug . '-' . $counter++;
        }

        // Generate DB credentials
        $credentials = $this->dbManager->generateCredentials($slug);

        $company = Company::create([
            'name'          => $validated['company_name'],
            'slug'          => $slug,
            'email'         => $validated['email'],
            'timezone'      => 'UTC',
            'currency'      => 'LKR',
            'status'        => 'pending',   // requires admin approval before login
            'trial_ends_at' => now()->addDays(14),
            ...$credentials,
        ]);

        // Provision company database
        $created = $this->dbManager->createCompanyDatabase($company);

        if ($created) {
            $this->dbManager->runCompanyMigrations($company);

            // Create a default branch that reuses the company DB (same as platform-provisioned flow).
            // This ensures the company DB gets all branch-level tables (rooms, bookings, staff, etc.)
            $defaultBranch = Branch::create([
                'company_id'  => $company->id,
                'name'        => $company->name,
                'address'     => '-',
                'city'        => '-',
                'country'     => '-',
                'phone'       => '-',
                'email'       => $company->email,
                'status'      => 'active',
                // Reuse company DB — no separate branch database needed for the first branch
                'db_database' => $company->db_database,
                'db_username' => $company->db_username,
                'db_password' => $company->db_password,
                'db_host'     => $company->db_host ?? '127.0.0.1',
                'db_port'     => $company->db_port ?? '3306',
            ]);

            // Run branch-level migrations on the company DB (rooms, bookings, customers, etc.)
            $this->branchManager->runBranchMigrations($defaultBranch);

            // Also sync this branch to the company DB branches table
            try {
                DB::connection('company')->table('branches')->insert([
                    'id'          => $defaultBranch->id,
                    'name'        => $defaultBranch->name,
                    'address'     => $defaultBranch->address,
                    'city'        => $defaultBranch->city,
                    'country'     => $defaultBranch->country,
                    'phone'       => $defaultBranch->phone,
                    'email'       => $defaultBranch->email,
                    'status'      => $defaultBranch->status,
                    'manager_id'  => null,
                    'db_database' => $defaultBranch->db_database,
                    'db_username' => $defaultBranch->db_username,
                    'db_password' => $defaultBranch->db_password,
                    'db_host'     => $defaultBranch->db_host,
                    'db_port'     => $defaultBranch->db_port,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            } catch (\Exception $e) {
                // Non-fatal
            }

            // Create company admin user in company DB, assigned to the default branch
            $userId = DB::connection('company')->table('users')->insertGetId([
                'name'       => $validated['your_name'],
                'email'      => $validated['email'],
                'password'   => Hash::make($validated['password']),
                'role'       => 'company_admin',
                'branch_id'  => $defaultBranch->id,
                'is_active'  => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // Store selected plan but do NOT activate until admin approves
        if (!empty($validated['plan_id'])) {
            $plan = Plan::find($validated['plan_id']);
            Subscription::create([
                'company_id'    => $company->id,
                'plan_id'       => $plan->id,
                'billing_cycle' => 'monthly',
                'status'        => 'pending',
                'starts_at'     => now(),
                'amount'        => $plan->price_monthly,
            ]);
        }

        // Redirect to the main site pending-approval page
        return redirect()->route('company.register.pending')
            ->with('pending_company', $validated['company_name']);
    }
}
