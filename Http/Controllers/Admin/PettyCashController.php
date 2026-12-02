<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Branch;
use App\Models\HotelAccount;
use App\Models\PettyCash;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class PettyCashController extends Controller
{
    public function index(Request $request)
    {
        $query = PettyCash::with(['createdBy', 'approvedBy']);

        if ($request->type) {
            $query->where('type', $request->type);
        }
        if ($request->status) {
            $query->where('status', $request->status);
        }

        $transactions = $query->latest()->paginate(20);

        // Running balance: approved topups minus approved expenses
        $totalTopups   = PettyCash::where('type', 'topup')->where('status', 'approved')->sum('amount');
        $totalExpenses = PettyCash::where('type', 'expense')->where('status', 'approved')->sum('amount');
        $balance       = $totalTopups - $totalExpenses;

        $pendingExpenses = PettyCash::where('type', 'expense')->where('status', 'pending')->count();

        return view('admin.petty-cash.index', compact(
            'transactions', 'balance', 'totalTopups', 'totalExpenses', 'pendingExpenses'
        ));
    }

    public function topup(Request $request)
    {
        $validated = $request->validate([
            'amount'      => 'required|numeric|min:0.01',
            'description' => 'nullable|string|max:255',
        ]);

        $description = $validated['description'] ?: 'Petty cash top-up';

        DB::transaction(function () use ($validated, $description) {
            $branchId = auth()->user()->branch_id ?? session('active_branch_id');

            // Check hotel account has sufficient balance
            $hotelAccount = HotelAccount::where('branch_id', $branchId)->first();
            if (!$hotelAccount) {
                throw new \RuntimeException('No Hotel Money account found for this branch.');
            }
            if ($hotelAccount->balance < $validated['amount']) {
                throw new \RuntimeException('Insufficient balance in Hotel Money.');
            }

            // Create topup entry (auto-approved)
            PettyCash::create([
                'branch_id'   => $branchId,
                'type'        => 'topup',
                'description' => $description,
                'amount'      => $validated['amount'],
                'category'    => 'other',
                'status'      => 'approved',
                'approved_by' => Auth::id(),
                'created_by'  => Auth::id(),
            ]);

            // Deduct from Hotel Money
            $hotelAccount->debit(
                $validated['amount'],
                "Petty cash top-up: {$description}",
                null,
                'petty_cash',
                Auth::id()
            );
        });

        return redirect()->route('admin.petty-cash.index')->with('success', 'Petty cash topped up successfully.');
    }

    public function create()
    {
        return view('admin.petty-cash.create');
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'description'   => 'required|string',
            'amount'        => 'required|numeric|min:0.01',
            'category'      => 'required|in:office_supplies,repairs,employee_reimbursement,utilities,food,transport,other',
            'receipt_number' => 'nullable|string|max:50',
        ]);

        $branchId = auth()->user()->branch_id ?? session('active_branch_id');

        PettyCash::create([
            ...$validated,
            'branch_id'  => $branchId,
            'type'       => 'expense',
            'status'     => 'pending',
            'created_by' => Auth::id(),
        ]);

        return redirect()->route('admin.petty-cash.index')->with('success', 'Expense submitted for approval.');
    }

    public function show(PettyCash $pettyCash)
    {
        $pettyCash->load(['createdBy', 'approvedBy']);
        return view('admin.petty-cash.show', compact('pettyCash'));
    }

    public function edit(PettyCash $pettyCash)
    {
        return view('admin.petty-cash.edit', compact('pettyCash'));
    }

    public function update(Request $request, PettyCash $pettyCash)
    {
        $validated = $request->validate([
            'description'   => 'required|string',
            'amount'        => 'required|numeric|min:0.01',
            'category'      => 'required|in:office_supplies,repairs,employee_reimbursement,utilities,food,transport,other',
            'receipt_number' => 'nullable|string|max:50',
        ]);

        $pettyCash->update($validated);
        return redirect()->route('admin.petty-cash.index')->with('success', 'Expense updated.');
    }

    public function destroy(PettyCash $pettyCash)
    {
        $pettyCash->delete();
        return redirect()->route('admin.petty-cash.index')->with('success', 'Entry deleted.');
    }

    public function approve(PettyCash $pettyCash)
    {
        if ($pettyCash->status !== 'pending') {
            return back()->with('error', 'Only pending requests can be approved.');
        }

        // Check petty cash has sufficient balance for expenses
        if ($pettyCash->type === 'expense') {
            $totalTopups   = PettyCash::where('type', 'topup')->where('status', 'approved')->sum('amount');
            $totalExpenses = PettyCash::where('type', 'expense')->where('status', 'approved')->sum('amount');
            $balance       = $totalTopups - $totalExpenses;

            if ($balance < $pettyCash->amount) {
                return back()->with('error', 'Insufficient petty cash balance. Please top up first.');
            }
        }

        $pettyCash->update([
            'status'      => 'approved',
            'approved_by' => Auth::id(),
        ]);

        return back()->with('success', 'Expense approved from petty cash.');
    }

    public function reject(PettyCash $pettyCash)
    {
        $pettyCash->update(['status' => 'rejected', 'approved_by' => Auth::id()]);
        return back()->with('success', 'Request rejected.');
    }
}
