<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashDeposit;
use App\Models\HotelAccount;
use App\Models\HotelTransaction;
use App\Models\Branch;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class HotelAccountController extends Controller
{
    public function index()
    {
        $accounts = HotelAccount::with('branch')->get();
        $totalBalance = $accounts->sum('balance');
        $totalCredits = $accounts->sum('total_credits');
        $totalDebits  = $accounts->sum('total_debits');

        // Unconfirmed payment credits — only card/bank transfer (reference_type 'booking').
        // Cash payments no longer create hotel_transactions; they go through cash deposits.
        $pendingCreditsQuery = HotelTransaction::where('type', 'credit')
            ->where('reference_type', 'booking')
            ->whereNull('confirmed_at');

        // Pending refund debits awaiting manager confirmation
        $pendingRefundsQuery = HotelTransaction::where('type', 'debit')
            ->where('reference_type', 'refund')
            ->whereNull('confirmed_at');

        $pendingConfirmations = $pendingCreditsQuery->count() + $pendingRefundsQuery->count();
        $pendingAmount        = $pendingCreditsQuery->sum('net_amount');

        // Pending cash deposits awaiting admin confirmation
        $pendingCashDeposits = CashDeposit::where('status', 'pending')
            ->with('staff')
            ->latest()
            ->get();

        return view('admin.accounts.index', compact(
            'accounts', 'totalBalance', 'totalCredits', 'totalDebits',
            'pendingConfirmations', 'pendingAmount', 'pendingCashDeposits'
        ));
    }

    public function show(HotelAccount $hotelAccount)
    {
        $hotelAccount->load('branch');
        $transactions = $hotelAccount->transactions()
            ->with('createdBy')
            ->latest()
            ->paginate(20);

        return view('admin.accounts.show', compact('hotelAccount', 'transactions'));
    }

    public function transactions(Request $request)
    {
        $query = HotelTransaction::with(['account.branch', 'createdBy']);

        if ($request->type) {
            $query->where('type', $request->type);
        }
        if ($request->reference_type) {
            $query->where('reference_type', $request->reference_type);
        }
        if ($request->confirmed === '1') {
            $query->whereNotNull('confirmed_at');
        } elseif ($request->confirmed === '0') {
            $query->whereNull('confirmed_at')->where(function ($q) {
                $q->where(function ($q2) {
                    $q2->where('type', 'credit')->where('reference_type', 'booking');
                })->orWhere(function ($q2) {
                    $q2->where('type', 'debit')->where('reference_type', 'refund');
                });
            });
        }
        if ($request->date_from) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $transactions = $query->latest()->paginate(20);
        return view('admin.accounts.transactions', compact('transactions'));
    }

    public function confirmTransaction(HotelTransaction $transaction)
    {
        if ($transaction->isConfirmed()) {
            return back()->with('error', 'This transaction is already confirmed.');
        }

        DB::transaction(function () use ($transaction) {
            $netAmount = $transaction->net_amount ?? $transaction->amount;
            $account   = $transaction->account;
            $account->balance       = $account->balance + $netAmount;
            $account->total_credits = $account->total_credits + $netAmount;
            $account->save();

            $transaction->update([
                'confirmed_at'  => now(),
                'confirmed_by'  => Auth::id(),
                'balance_after' => $account->balance,
            ]);

            if ($transaction->payment_id) {
                $payment   = Payment::find($transaction->payment_id);
                $isCash    = $payment && $payment->payment_method === 'cash';

                if ($isCash && $payment) {
                    // Create a confirmed cash deposit entry for this cash payment
                    $deposit = CashDeposit::create([
                        'branch_id'    => $account->branch_id,
                        'staff_id'     => $payment->processed_by,
                        'amount'       => $payment->amount,
                        'note'         => "Confirmed via Hotel Money (booking #{$payment->booking?->booking_number})",
                        'status'       => 'confirmed',
                        'confirmed_by' => Auth::id(),
                        'confirmed_at' => now(),
                    ]);
                    $payment->update(['cash_deposit_id' => $deposit->id, 'status' => 'completed']);
                } else {
                    Payment::where('id', $transaction->payment_id)->update(['status' => 'paid_confirmed']);
                }
            }
        });

        $netAmount = $transaction->net_amount ?? $transaction->amount;
        return back()->with('success', 'Payment confirmed. ' . ($transaction->bank_charge_amount > 0
            ? "Net credited: {$netAmount} (bank charge: {$transaction->bank_charge_amount} deducted)."
            : "Credited to Hotel Money."));
    }

    public function confirmRefund(HotelTransaction $transaction)
    {
        if ($transaction->reference_type !== 'refund' || $transaction->type !== 'debit') {
            return back()->with('error', 'Invalid transaction type.');
        }
        if ($transaction->isConfirmed()) {
            return back()->with('error', 'This refund is already confirmed.');
        }

        DB::transaction(function () use ($transaction) {
            $account  = $transaction->account;
            $amount   = $transaction->amount;
            $payment  = $transaction->payment_id ? Payment::find($transaction->payment_id) : null;
            $isCash   = $payment && $payment->payment_method === 'cash';

            // Confirm the pending transaction (set confirmed_at)
            $transaction->update([
                'confirmed_at'  => now(),
                'confirmed_by'  => Auth::id(),
            ]);

            if ($isCash) {
                // Cash refund: staff physically hands cash back to guest.
                // The refund payment stays 'pending' so it appears in the staff's
                // next cash deposit submission as a deduction (negative item).
                // Hotel account balance is adjusted when the net deposit is confirmed.
                if ($payment) {
                    $payment->update(['status' => 'pending']); // ensure still pending for deposit calc
                }
                // Do NOT debit hotel account now — it will net out at deposit confirmation.
            } else {
                // Card / bank transfer refund: debit hotel account immediately.
                $account->balance      -= $amount;
                $account->total_debits += $amount;
                $account->save();

                $transaction->update(['balance_after' => $account->balance]);

                if ($payment) {
                    $payment->update(['status' => 'completed']);
                }
            }
        });

        $payment  = $transaction->payment_id ? Payment::find($transaction->payment_id) : null;
        $isCash   = $payment && $payment->payment_method === 'cash';

        $msg = $isCash
            ? 'Cash refund confirmed. The amount will be deducted from the staff\'s next cash deposit.'
            : 'Refund confirmed and debited from Hotel Money.';

        return back()->with('success', $msg);
    }

    public function expenses(Request $request)
    {
        $branches    = Branch::where('status', 'active')->get();
        $query       = \App\Models\PettyCash::with(['branch', 'createdBy', 'approvedBy']);

        if ($request->branch_id) {
            $query->where('branch_id', $request->branch_id);
        }
        if ($request->status) {
            $query->where('status', $request->status);
        }

        $expenses      = $query->latest()->paginate(20);
        $totalApproved = \App\Models\PettyCash::where('status', 'approved')->sum('amount');

        return view('admin.accounts.expenses', compact('expenses', 'branches', 'totalApproved'));
    }
}
