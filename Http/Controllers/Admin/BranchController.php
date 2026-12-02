<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\User;
use App\Services\BranchDatabaseManager;
use App\Services\CompanyDatabaseManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class BranchController extends Controller
{
    public function __construct(
        private BranchDatabaseManager $dbManager,
        private CompanyDatabaseManager $companyDbManager,
    ) {}

    public function index()
    {
        $company  = app('current_company');
        $maxBranches    = $company ? $company->maxBranches() : -1;
        $currentBranches = $company ? $company->branchCount() : 0;
        $canAddBranch   = $company ? $company->canAddBranch() : true;

        $branches = Branch::with('manager')->paginate(15);

        // Fetch counts from each branch's own database
        foreach ($branches as $branch) {
            if ($branch->db_database) {
                try {
                    $this->dbManager->configureBranchConnection($branch);
                    $conn = 'branch_' . $branch->id;
                    $branch->rooms_count    = \DB::connection($conn)->table('rooms')->where('branch_id', $branch->id)->count();
                    $branch->staff_count    = \DB::connection($conn)->table('staff')->where('branch_id', $branch->id)->count();
                    $branch->bookings_count = \DB::connection($conn)->table('bookings')->where('branch_id', $branch->id)->count();
                } catch (\Exception $e) {
                    $branch->rooms_count = $branch->staff_count = $branch->bookings_count = 0;
                }
            } else {
                $branch->rooms_count = $branch->staff_count = $branch->bookings_count = 0;
            }
        }

        return view('admin.branches.index', compact('branches', 'maxBranches', 'currentBranches', 'canAddBranch'));
    }

    public function create()
    {
        $company = app('current_company');
        if ($company && !$company->canAddBranch()) {
            $max = $company->maxBranches();
            return redirect()->route('admin.branches.index')
                ->with('error', "Your plan allows a maximum of {$max} branch" . ($max === 1 ? '' : 'es') . ". Please upgrade your plan to add more branches.");
        }

        $managers = User::whereIn('role', ['branch_manager', 'manager'])->get();
        return view('admin.branches.create', compact('managers'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'address' => 'required|string',
            'city' => 'required|string|max:100',
            'country' => 'required|string|max:100',
            'phone' => 'required|string|max:20',
            'email' => 'required|email|max:255',
            'status' => 'required|in:active,inactive',
            'manager_id' => 'nullable|exists:users,id',
        ]);

        // Auto-generate database credentials
        $slug = Str::slug($validated['name'], '_');
        $validated['db_database'] = 'hotelcms_branch_' . $slug;
        $validated['db_username'] = 'hotel_' . Str::random(8);
        $validated['db_password'] = Str::random(16);
        $validated['db_host'] = '127.0.0.1';
        $validated['db_port'] = '3306';

        // Associate branch with the current company
        $company = app('current_company');
        if ($company) {
            if (!$company->canAddBranch()) {
                $max = $company->maxBranches();
                return redirect()->route('admin.branches.index')
                    ->with('error', "Your plan allows a maximum of {$max} branch" . ($max === 1 ? '' : 'es') . ". Please upgrade your plan to add more branches.");
            }
            $validated['company_id'] = $company->id;
        }

        $branch = Branch::create($validated);

        // Sync branch record to the company DB so it appears in the company's branches table
        if ($company) {
            try {
                $this->companyDbManager->configureCompanyConnection($company);
                DB::connection('company')->table('branches')->insert([
                    'id'          => $branch->id,
                    'name'        => $branch->name,
                    'address'     => $branch->address,
                    'city'        => $branch->city,
                    'country'     => $branch->country,
                    'phone'       => $branch->phone,
                    'email'       => $branch->email,
                    'status'      => $branch->status,
                    'manager_id'  => $branch->manager_id,
                    'db_database' => $branch->db_database,
                    'db_username' => $branch->db_username,
                    'db_password' => $branch->db_password,
                    'db_host'     => $branch->db_host,
                    'db_port'     => $branch->db_port,
                    'created_at'  => now(),
                    'updated_at'  => now(),
                ]);
            } catch (\Exception $e) {
                // Non-fatal — main DB remains source of truth
            }
        }

        // Create the branch database and MySQL user
        $created = $this->dbManager->createBranchDatabase($branch);

        // Auto-select this branch in the session if none is currently selected
        if (! $request->session()->has('active_branch_id')) {
            $request->session()->put('active_branch_id', $branch->id);
        }

        if ($created) {
            // Run branch-specific migrations
            $this->dbManager->runBranchMigrations($branch);
            return redirect()->route('admin.branches.index')
                ->with('success', 'Branch created successfully with its own database.');
        }

        return redirect()->route('admin.branches.index')
            ->with('success', 'Branch created. Note: database setup may require manual configuration.');
    }

    public function show(Branch $branch)
    {
        $rooms = collect();
        $staff = collect();
        $recentBookings = collect();

        if ($branch->db_database) {
            try {
                $this->dbManager->configureBranchConnection($branch);
                $rooms          = \App\Models\Room::where('branch_id', $branch->id)->get();
                $staff          = \App\Models\Staff::where('branch_id', $branch->id)->get();
                $recentBookings = \App\Models\Booking::where('branch_id', $branch->id)->latest()->take(5)->get();
            } catch (\Exception $e) {
                // Branch DB not yet provisioned
            }
        }

        return view('admin.branches.show', compact('branch', 'rooms', 'staff', 'recentBookings'));
    }

    public function edit(Branch $branch)
    {
        $managers = User::whereIn('role', ['branch_manager', 'manager'])->get();
        return view('admin.branches.edit', compact('branch', 'managers'));
    }

    public function update(Request $request, Branch $branch)
    {
        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'address' => 'required|string',
            'city' => 'required|string|max:100',
            'country' => 'required|string|max:100',
            'phone' => 'required|string|max:20',
            'email' => 'required|email|max:255',
            'status' => 'required|in:active,inactive',
            'manager_id' => 'nullable|exists:users,id',
        ]);

        // If branch has no DB credentials yet (legacy branch), generate them
        if (empty($branch->db_database)) {
            $slug = Str::slug($validated['name'], '_');
            $validated['db_database'] = 'hotelcms_branch_' . $slug;
            $validated['db_username'] = 'hotel_' . Str::random(8);
            $validated['db_password'] = Str::random(16);
            $validated['db_host'] = '127.0.0.1';
            $validated['db_port'] = '3306';

            $branch->update($validated);
            $branch->refresh();

            $created = $this->dbManager->createBranchDatabase($branch);
            if ($created) {
                $this->dbManager->runBranchMigrations($branch);
            }
        } else {
            $branch->update($validated);
        }

        return redirect()->route('admin.branches.index')->with('success', 'Branch updated successfully.');
    }

    public function destroy(Branch $branch)
    {
        $branch->delete();
        return redirect()->route('admin.branches.index')->with('success', 'Branch deleted successfully.');
    }

    /**
     * Run pending migrations on a specific branch database.
     */
    public function migrate(Branch $branch)
    {
        abort_unless(auth()->user()->isSuperAdmin(), 403);

        if (!$branch->db_database) {
            return back()->with('error', 'This branch has no database configured.');
        }

        try {
            $output = $this->dbManager->runBranchMigrations($branch);
            $output = trim($output);
            $message = $output ?: 'Nothing to migrate — all migrations are already up to date.';
            return back()->with('migrate_output', $message)->with('migrate_branch', $branch->name);
        } catch (\Exception $e) {
            return back()->with('error', 'Migration failed: ' . $e->getMessage());
        }
    }

    /**
     * Switch the active branch for super admin.
     */
    public function switchBranch(Request $request)
    {
        $request->validate([
            'branch_id' => 'nullable|exists:branches,id',
        ]);

        if (empty($request->branch_id)) {
            $request->session()->forget('active_branch_id');
            return redirect()->back()->with('success', 'Viewing all branches.');
        }

        $branch = Branch::findOrFail($request->branch_id);
        $request->session()->put('active_branch_id', $branch->id);

        return redirect()->back()->with('success', "Switched to branch: {$branch->name}");
    }
}
