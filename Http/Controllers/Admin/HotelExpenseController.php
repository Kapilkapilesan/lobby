<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HotelAccount;
use App\Models\HotelExpense;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class HotelExpenseController extends Controller
{
    public function index(Request $request)
    {
        $query = HotelExpense::with(['createdBy', 'paidBy'])->latest('expense_date');

        if ($request->category) {
            $query->where('category', $request->category);
        }
        if ($request->status) {
            $query->where('status', $request->status);
        }
        if ($request->date_from) {
            $query->whereDate('expense_date', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('expense_date', '<=', $request->date_to);
        }

        $expenses = $query->paginate(20)->withQueryString();

        // Summary cards
        $now              = now();
        $monthStart       = $now->copy()->startOfMonth();
        $totalThisMonth   = HotelExpense::whereDate('expense_date', '>=', $monthStart)->sum('amount');
        $totalPaid        = HotelExpense::where('status', 'paid')->sum('amount');
        $totalPending     = HotelExpense::where('status', 'pending')->sum('amount');

        // Hotel account balance — only visible to hotel_money permission
        $user             = auth()->user();
        $branchId         = $request->get('current_branch')?->id;
        $hotelAccount     = ($branchId && ($user->isAdminOrManager() || $user->hasPermission('hotel_money')))
                            ? HotelAccount::forBranch($branchId)
                            : null;

        $categories = HotelExpense::CATEGORIES;

        return view('admin.expenses.index', compact(
            'expenses', 'categories', 'totalThisMonth',
            'totalPaid', 'totalPending', 'hotelAccount'
        ));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'category'         => 'required|in:' . implode(',', array_keys(HotelExpense::CATEGORIES)),
            'name'             => 'required|string|max:255',
            'amount'           => 'required|numeric|min:0.01',
            'expense_date'     => 'required|date',
            'notes'            => 'nullable|string|max:1000',
            'reference_number' => 'nullable|string|max:100',
            'pay_now'          => 'nullable|boolean',
        ]);

        $payNow = $request->boolean('pay_now');

        DB::transaction(function () use ($validated, $payNow, $request) {
            $expense = HotelExpense::create([
                'category'         => $validated['category'],
                'name'             => $validated['name'],
                'amount'           => $validated['amount'],
                'expense_date'     => $validated['expense_date'],
                'notes'            => $validated['notes'] ?? null,
                'reference_number' => $validated['reference_number'] ?? null,
                'status'           => $payNow ? 'paid' : 'pending',
                'created_by'       => Auth::id(),
                'paid_by'          => $payNow ? Auth::id() : null,
                'paid_at'          => $payNow ? now() : null,
            ]);

            if ($payNow) {
                $this->debitHotelAccount($expense, $request);
            }
        });

        return back()->with('success', 'Expense recorded successfully.');
    }

    public function markPaid(Request $request, HotelExpense $hotelExpense)
    {
        if (!$hotelExpense->isPending()) {
            return back()->with('error', 'Expense is already paid.');
        }

        DB::transaction(function () use ($hotelExpense, $request) {
            $hotelExpense->update([
                'status'  => 'paid',
                'paid_by' => Auth::id(),
                'paid_at' => now(),
            ]);

            $this->debitHotelAccount($hotelExpense, $request);
        });

        return back()->with('success', 'Expense marked as paid and deducted from Hotel Money.');
    }

    public function destroy(HotelExpense $hotelExpense)
    {
        if (!$hotelExpense->isPending()) {
            return back()->with('error', 'Only pending expenses can be deleted.');
        }

        $hotelExpense->delete();

        return back()->with('success', 'Expense deleted.');
    }

    private function debitHotelAccount(HotelExpense $expense, Request $request): void
    {
        $branchId = $request->get('current_branch')?->id;
        if (!$branchId) {
            return;
        }

        $account = HotelAccount::forBranch($branchId);
        $account->debit(
            (float) $expense->amount,
            $expense->categoryLabel() . ': ' . $expense->name,
            $expense->id,
            'hotel_expense',
            Auth::id()
        );

        // Link the transaction back to the expense
        $txId = $account->transactions()->latest('id')->value('id');
        $expense->update(['hotel_transaction_id' => $txId]);
    }
}
