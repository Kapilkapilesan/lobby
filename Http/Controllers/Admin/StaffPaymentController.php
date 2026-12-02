<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\HotelAccount;
use App\Models\Staff;
use App\Models\StaffPayment;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class StaffPaymentController extends Controller
{
    public function index(Request $request)
    {
        $query = StaffPayment::with(['staff.user', 'processedBy']);

        if ($request->staff_id) {
            $query->where('staff_id', $request->staff_id);
        }
        if ($request->payment_type) {
            $query->where('payment_type', $request->payment_type);
        }
        if ($request->month) {
            $query->whereYear('created_at', substr($request->month, 0, 4))
                  ->whereMonth('created_at', substr($request->month, 5, 2));
        }

        $payments  = $query->latest()->paginate(20);
        $allStaff  = Staff::with('user')->where('status', 'active')->get();
        $account   = HotelAccount::forBranch(auth()->user()->branch_id);

        return view('admin.staff.payments.index', compact('payments', 'allStaff', 'account'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'staff_id'     => ['required', Rule::exists(Staff::class, 'id')],
            'payment_type' => 'required|in:salary,advance,bonus,deduction',
            'amount'       => 'required|numeric|min:1',
            'notes'        => 'nullable|string|max:255',
            'payment_month'=> 'nullable|date',
        ]);

        $staff   = Staff::with('user')->findOrFail($validated['staff_id']);
        $account = HotelAccount::forBranch(auth()->user()->branch_id);

        // For deductions, direction is opposite — add back to hotel money
        $isDeduction = $validated['payment_type'] === 'deduction';

        if (!$isDeduction && $account->balance < $validated['amount']) {
            return back()
                ->withInput()
                ->with('error', "Insufficient hotel money balance. Available: " . number_format($account->balance, 2) . ". Required: " . number_format($validated['amount'], 2) . ".");
        }

        $balanceBefore = $account->balance;

        $label = match($validated['payment_type']) {
            'salary'    => 'Salary',
            'advance'   => 'Salary Advance',
            'bonus'     => 'Bonus',
            'deduction' => 'Deduction Recovery',
        };

        if ($isDeduction) {
            $account->credit(
                $validated['amount'],
                "{$label} — {$staff->user->name}",
                null, 'staff_payment',
                auth()->id()
            );
        } else {
            $account->debit(
                $validated['amount'],
                "{$label} — {$staff->user->name}",
                null, 'staff_payment',
                auth()->id()
            );
        }

        StaffPayment::create([
            'staff_id'        => $validated['staff_id'],
            'payment_type'    => $validated['payment_type'],
            'amount'          => $validated['amount'],
            'notes'           => $validated['notes'],
            'hotel_account_id'=> $account->id,
            'balance_before'  => $balanceBefore,
            'balance_after'   => $account->fresh()->balance,
            'processed_by'    => auth()->id(),
            'payment_month'   => $validated['payment_month'] ?? now()->startOfMonth(),
        ]);

        return back()->with('success', "{$label} of " . number_format($validated['amount'], 2) . " processed for {$staff->user->name}.");
    }
}
