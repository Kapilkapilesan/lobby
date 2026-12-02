<?php

namespace App\Http\Controllers\Platform;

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
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class CompanyController extends Controller
{
    public function __construct(
        private CompanyDatabaseManager $dbManager,
        private BranchDatabaseManager  $branchManager,
    ) {}

    public function index()
    {
        $companies = Company::with('activeSubscription.plan')
            ->latest()
            ->paginate(20);

        return view('platform.companies.index', compact('companies'));
    }

    public function create()
    {
        $plans = Plan::where('is_active', true)->get();
        return view('platform.companies.create', compact('plans'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'slug' => 'required|string|max:63|unique:companies,slug|regex:/^[a-z0-9\-]+$/',
            'email' => 'required|email|unique:companies,email',
            'phone' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:100',
            'timezone' => 'nullable|string|max:50',
            'plan_id' => 'nullable|exists:plans,id',
            'admin_name' => 'required|string|max:255',
            'admin_email' => 'required|email',
            'admin_password' => 'required|string|min:8',
        ]);

        // Generate company DB credentials
        $credentials = $this->dbManager->generateCredentials($validated['slug']);

        $company = Company::create([
            'name' => $validated['name'],
            'slug' => $validated['slug'],
            'email' => $validated['email'],
            'phone' => $validated['phone'] ?? null,
            'country' => $validated['country'] ?? null,
            'timezone' => $validated['timezone'] ?? 'UTC',
            'status' => 'trial',
            'trial_ends_at' => now()->addDays(14),
            ...$credentials,
        ]);

        // Provision company database
        $created = $this->dbManager->createCompanyDatabase($company);
        $provisionError = null;

        if ($created) {
            try {
                $this->dbManager->runCompanyMigrations($company);

                // Auto-create a default branch that reuses the company DB.
                // This is the single property/location for this company.
                // The branch DB credentials mirror the company DB so all
                // operational data (rooms, bookings, customers) lives in
                // the same hotelcms_company_* database.
                $defaultBranch = Branch::create([
                    'company_id'  => $company->id,
                    'name'        => $company->name,
                    'address'     => '-',
                    'city'        => $company->country ?? '-',
                    'country'     => $company->country ?? '-',
                    'phone'       => $company->phone   ?? '-',
                    'email'       => $company->email,
                    'status'      => 'active',
                    // Reuse the company DB — no separate branch database needed
                    'db_database' => $company->db_database,
                    'db_username' => $company->db_username,
                    'db_password' => $company->db_password,
                    'db_host'     => $company->db_host ?? '127.0.0.1',
                    'db_port'     => $company->db_port ?? '3306',
                ]);

                // Run branch-level migrations on the company DB (creates
                // rooms, bookings, customers, invoices, etc. tables)
                $this->branchManager->runBranchMigrations($defaultBranch);

                // Create company admin user in company DB, assigned to the branch
                DB::connection('company')->table('users')->insert([
                    'name'       => $validated['admin_name'],
                    'email'      => $validated['admin_email'],
                    'password'   => Hash::make($validated['admin_password']),
                    'role'       => 'company_admin',
                    'branch_id'  => $defaultBranch->id,
                    'is_active'  => true,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } catch (\Exception $e) {
                $provisionError = $e->getMessage();
                Log::error('Company migration/user creation failed: ' . $provisionError, ['company_id' => $company->id]);
            }
        }

        // Assign plan subscription if provided
        if (!empty($validated['plan_id'])) {
            $plan = Plan::find($validated['plan_id']);
            Subscription::create([
                'company_id' => $company->id,
                'plan_id' => $plan->id,
                'billing_cycle' => 'monthly',
                'status' => 'active',
                'starts_at' => now(),
                'amount' => $plan->price_monthly,
            ]);

            $company->update(['status' => 'active']);
        }

        if (!$created || $provisionError) {
            $msg = !$created ? 'DB creation failed.' : 'Migrations failed: ' . $provisionError;
            return redirect()->route('platform.companies.show', $company)
                ->with('warning', "Company '{$company->name}' created but database provisioning failed. Use Re-provision to retry. Error: {$msg}");
        }

        return redirect()->route('platform.companies.show', $company)
            ->with('success', "Company '{$company->name}' created successfully. Database provisioned.");
    }

    public function show(Company $company)
    {
        $company->load('subscriptions.plan');

        $branchCount = 0;
        $users = collect();

        try {
            $this->dbManager->configureCompanyConnection($company);
            $branchCount = \App\Models\Branch::withoutGlobalScopes()->where('company_id', $company->id)->count();
            $users = collect(DB::connection('company')->table('users')->orderBy('created_at')->get());
        } catch (\Exception $e) {
            // Company DB may not be accessible
        }

        return view('platform.companies.show', compact('company', 'branchCount', 'users'));
    }

    public function edit(Company $company)
    {
        $plans = Plan::where('is_active', true)->get();
        return view('platform.companies.edit', compact('company', 'plans'));
    }

    public function update(Request $request, Company $company)
    {
        $validated = $request->validate([
            'name'     => 'required|string|max:255',
            'slug'     => 'required|string|max:63|unique:companies,slug,' . $company->id . '|regex:/^[a-z0-9\-]+$/',
            'email'    => 'required|email|unique:companies,email,' . $company->id,
            'phone'    => 'nullable|string|max:20',
            'country'  => 'nullable|string|max:100',
            'timezone' => 'nullable|string|max:50',
            'currency' => 'nullable|string|max:3',
            'logo'     => 'nullable|image|max:2048',
        ]);

        if ($request->hasFile('logo')) {
            if ($company->logo) {
                Storage::disk('public')->delete($company->logo);
            }
            $validated['logo'] = $request->file('logo')->store('company-logos', 'public');
        } else {
            unset($validated['logo']);
        }

        $company->update($validated);

        return redirect()->route('platform.companies.show', $company)
            ->with('success', 'Company updated successfully.');
    }

    public function approve(Company $company)
    {
        // Activate any pending subscriptions
        $company->subscriptions()->where('status', 'pending')->update(['status' => 'active']);

        $company->update([
            'status'        => 'trial',
            'trial_ends_at' => now()->addDays(14),
        ]);

        return redirect()->back()->with('success', "Company '{$company->name}' approved. 14-day trial started.");
    }

    public function suspend(Company $company)
    {
        $company->update(['status' => 'suspended']);
        return redirect()->back()->with('success', "Company '{$company->name}' has been suspended.");
    }

    public function activate(Company $company)
    {
        $company->update(['status' => 'active']);
        return redirect()->back()->with('success', "Company '{$company->name}' has been activated.");
    }

    public function addUser(Request $request, Company $company)
    {
        $request->validate([
            'name'     => 'required|string|max:255',
            'email'    => 'required|email|max:255',
            'password' => 'required|string|min:8',
            'role'     => 'required|in:company_admin,branch_admin,branch_manager,branch_staff',
        ]);

        $this->dbManager->configureCompanyConnection($company);

        $exists = DB::connection('company')->table('users')->where('email', $request->email)->exists();
        if ($exists) {
            return redirect()->back()->with('error', 'A user with that email already exists in this company.');
        }

        DB::connection('company')->table('users')->insert([
            'name'       => $request->name,
            'email'      => $request->email,
            'password'   => Hash::make($request->password),
            'role'       => $request->role,
            'is_active'  => true,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return redirect()->back()->with('success', "User '{$request->name}' added to {$company->name}.");
    }

    public function updateDbCredentials(Request $request, Company $company)
    {
        $request->validate([
            'db_host'     => 'required|string|max:255',
            'db_port'     => 'required|string|max:10',
            'db_username' => 'required|string|max:100',
            'db_password' => 'nullable|string|max:255',
        ]);

        $company->update([
            'db_host'     => $request->db_host,
            'db_port'     => $request->db_port,
            'db_username' => $request->db_username,
            'db_password' => $request->filled('db_password')
                ? $request->db_password
                : $company->db_password,
        ]);

        // Also update the branch that shares these credentials
        \App\Models\Branch::where('company_id', $company->id)
            ->where('db_database', $company->db_database)
            ->update([
                'db_host'     => $company->db_host,
                'db_port'     => $company->db_port,
                'db_username' => $company->db_username,
                'db_password' => $company->db_password,
            ]);

        return redirect()->back()->with('success', 'Database credentials updated. Use Re-provision to apply.');
    }

    public function updateCustomDomain(Request $request, Company $company)
    {
        $request->validate([
            'custom_domain' => [
                'nullable',
                'string',
                'max:253',
                'regex:/^([a-zA-Z0-9]([a-zA-Z0-9\-]{0,61}[a-zA-Z0-9])?\.)+[a-zA-Z]{2,}$/',
                \Illuminate\Validation\Rule::unique('companies', 'custom_domain')->ignore($company->id),
            ],
        ]);

        $company->update(['custom_domain' => $request->filled('custom_domain') ? strtolower($request->custom_domain) : null]);

        return redirect()->back()->with('success',
            $company->custom_domain
                ? "Custom domain set to {$company->custom_domain}."
                : 'Custom domain removed.'
        );
    }

    public function reprovision(Company $company)
    {
        $created = $this->dbManager->createCompanyDatabase($company);

        if (!$created) {
            return redirect()->back()->with('error', 'Failed to create/access the company database. Check logs for details.');
        }

        try {
            $this->dbManager->runCompanyMigrations($company);

            // Ensure a default branch exists for this company
            $defaultBranch = Branch::where('company_id', $company->id)->first();

            if (!$defaultBranch) {
                $defaultBranch = Branch::create([
                    'company_id'  => $company->id,
                    'name'        => $company->name,
                    'address'     => '-',
                    'city'        => $company->country ?? '-',
                    'country'     => $company->country ?? '-',
                    'phone'       => $company->phone   ?? '-',
                    'email'       => $company->email,
                    'status'      => 'active',
                    'db_database' => $company->db_database,
                    'db_username' => $company->db_username,
                    'db_password' => $company->db_password,
                    'db_host'     => $company->db_host ?? '127.0.0.1',
                    'db_port'     => $company->db_port ?? '3306',
                ]);
            }

            // Run branch migrations (idempotent — safe to re-run)
            $this->branchManager->runBranchMigrations($defaultBranch);

            // Update any admin users that have no branch_id
            DB::connection('company')->table('users')
                ->whereNull('branch_id')
                ->update(['branch_id' => $defaultBranch->id]);

        } catch (\Exception $e) {
            Log::error('Reprovision migrations failed: ' . $e->getMessage(), ['company_id' => $company->id]);
            return redirect()->back()->with('error', 'Database created but setup failed: ' . $e->getMessage());
        }

        return redirect()->back()->with('success', 'Database re-provisioned successfully. Default branch created and admin users updated.');
    }

    public function destroy(Company $company)
    {
        $companyName = $company->name;

        // Drop company database and MySQL user
        $this->dbManager->dropCompanyDatabase($company);

        $company->delete();

        return redirect()->route('platform.companies.index')
            ->with('success', "Company '{$companyName}' and its database have been permanently deleted.");
    }
}
