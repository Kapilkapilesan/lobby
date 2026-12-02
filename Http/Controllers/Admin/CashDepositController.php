<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\CashDeposit;
use App\Models\HotelAccount;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;

class CashDepositController extends Controller
{
    public function index()
    {
        $user      = Auth::user();
        $staffId   = $user->id;
        $isManager = $user->isAdminOrManager();

        // My unsettled payments grouped by the date they were collected
        $myPending = Payment::where('payment_method', 'cash')
            ->whereNull('cash_deposit_id')
            ->where('status', 'pending')
            ->where('processed_by', $staffId)
            ->with('booking')
            ->orderBy('created_at')
            ->get();

        $myDailyCollections = $myPending
            ->groupBy(fn($p) => $p->created_at->toDateString())
            ->map(function ($payments, $date) {
                $collected = (float) $payments->where('payment_type', '!=', 'refund')->sum('amount');
                $refunds   = (float) $payments->where('payment_type', 'refund')->sum('amount');
                return [
                    'date'      => $date,
                    'collected' => $collected,
                    'refunds'   => $refunds,
                    'net'       => max(0, $collected - $refunds),
                    'count'     => $payments->where('payment_type', '!=', 'refund')->count(),
                ];
            })
            ->sortKeysDesc();

        // Per-day payment detail for the history modal (JSON-safe)
        $myDailyPayments = $myPending
            ->groupBy(fn($p) => $p->created_at->toDateString())
            ->map(fn($payments) => $payments->map(fn($p) => [
                'time'       => $p->created_at->format('h:i A'),
                'booking'    => $p->booking?->booking_number ?? null,
                'booking_id' => $p->booking_id,
                'type'       => str_replace('_', ' ', $p->payment_type),
                'is_refund'  => $p->payment_type === 'refund',
                'amount'     => (float) $p->amount,
                'notes'      => $p->notes,
            ])->values())
            ->toArray();

        $myWalletBalance  = (float) $myDailyCollections->sum('net');
        $myWalletCashIn   = (float) $myDailyCollections->sum('collected');
        $myWalletRefunds  = (float) $myDailyCollections->sum('refunds');

        $myPendingSettlements = CashDeposit::where('staff_id', $staffId)
            ->where('status', 'pending')
            ->latest()
            ->get();

        $mySettlementHistory = CashDeposit::where('staff_id', $staffId)
            ->with('confirmedBy')
            ->latest()
            ->paginate(15);

        $staffWallets       = collect();
        $totalUndeposited   = 0;
        $pendingSettlements = collect();
        $recentConfirmed    = collect();

        if ($isManager) {
            $staffWallets = Payment::where('payment_method', 'cash')
                ->whereNull('cash_deposit_id')
                ->where('status', 'pending')
                ->selectRaw('processed_by, payment_type, SUM(amount) as total, COUNT(*) as cnt')
                ->groupBy('processed_by', 'payment_type')
                ->get()
                ->groupBy('processed_by')
                ->map(function ($rows, $sid) {
                    $cashIn  = (float) $rows->where('payment_type', '!=', 'refund')->sum('total');
                    $refunds = (float) $rows->where('payment_type', 'refund')->sum('total');
                    return [
                        'staff'   => User::on('mysql')->find($sid),
                        'balance' => max(0, $cashIn - $refunds),
                        'cash_in' => $cashIn,
                        'refunds' => $refunds,
                        'count'   => (int) $rows->where('payment_type', '!=', 'refund')->sum('cnt'),
                    ];
                })
                ->sortByDesc('balance');

            $totalUndeposited = (float) $staffWallets->sum('balance');

            $pendingSettlements = CashDeposit::where('status', 'pending')
                ->with('staff')
                ->latest()
                ->get();

            $recentConfirmed = CashDeposit::where('status', 'confirmed')
                ->with(['staff', 'confirmedBy'])
                ->latest('confirmed_at')
                ->limit(10)
                ->get();
        }

        return view('admin.cash-deposits.index', compact(
            'isManager', 'myDailyCollections', 'myDailyPayments', 'myWalletBalance', 'myWalletCashIn',
            'myWalletRefunds', 'myPendingSettlements', 'mySettlementHistory',
            'staffWallets', 'totalUndeposited', 'pendingSettlements', 'recentConfirmed'
        ));
    }

    /**
     * Manager views a specific employee's wallet.
     */
    public function staffWallet(int $staffId)
    {
        if (!Auth::user()->isAdminOrManager()) {
            abort(403);
        }

        $staffUser = User::on('mysql')->findOrFail($staffId);

        $pendingPayments = Payment::where('payment_method', 'cash')
            ->whereNull('cash_deposit_id')
            ->where('status', 'pending')
            ->where('processed_by', $staffId)
            ->with('booking')
            ->orderBy('created_at')
            ->get();

        $dailyCollections = $pendingPayments
            ->groupBy(fn($p) => $p->created_at->toDateString())
            ->map(function ($payments, $date) {
                $collected = (float) $payments->where('payment_type', '!=', 'refund')->sum('amount');
                $refunds   = (float) $payments->where('payment_type', 'refund')->sum('amount');
                return [
                    'date'      => $date,
                    'collected' => $collected,
                    'refunds'   => $refunds,
                    'net'       => max(0, $collected - $refunds),
                    'count'     => $payments->where('payment_type', '!=', 'refund')->count(),
                ];
            })
            ->sortKeysDesc();

        $walletBalance = (float) $dailyCollections->sum('net');

        $dailyPayments = $pendingPayments
            ->groupBy(fn($p) => $p->created_at->toDateString())
            ->map(fn($payments) => $payments->map(fn($p) => [
                'time'       => $p->created_at->format('h:i A'),
                'booking'    => $p->booking?->booking_number ?? null,
                'booking_id' => $p->booking_id,
                'type'       => str_replace('_', ' ', $p->payment_type),
                'is_refund'  => $p->payment_type === 'refund',
                'amount'     => (float) $p->amount,
                'notes'      => $p->notes,
            ])->values())
            ->toArray();

        $pendingSettlements = CashDeposit::where('staff_id', $staffId)
            ->where('status', 'pending')
            ->latest()
            ->get();

        $settlementHistory = CashDeposit::where('staff_id', $staffId)
            ->with('confirmedBy')
            ->latest()
            ->paginate(20);

        return view('admin.cash-deposits.staff-wallet', compact(
            'staffUser', 'dailyCollections', 'dailyPayments', 'walletBalance',
            'pendingSettlements', 'settlementHistory'
        ));
    }

    /**
     * Employee submits their cash for settlement.
     * collection_date is set to the date of the earliest undeposited payment
     * so late submissions still appear under the correct collection date.
     */
    public function store(Request $request)
    {
        $request->validate([
            'note' => 'nullable|string|max:500',
        ]);

        $branchId = auth()->user()->branch_id ?? session('active_branch_id');
        $staffId  = Auth::id();

        $payments = Payment::where('payment_method', 'cash')
            ->whereNull('cash_deposit_id')
            ->where('status', 'pending')
            ->where('processed_by', $staffId)
            ->orderBy('created_at')
            ->get();

        $regularPayments = $payments->where('payment_type', '!=', 'refund');
        $refundPayments  = $payments->where('payment_type', 'refund');

        if ($regularPayments->isEmpty()) {
            return back()->with('error', 'Your wallet is empty — no undeposited cash found.');
        }

        $totalIn      = (float) $regularPayments->sum('amount');
        $totalRefunds = (float) $refundPayments->sum('amount');
        $netTotal     = max(0, $totalIn - $totalRefunds);

        // Use earliest payment date so late submissions are dated to the collection day
        $collectionDate = $payments->min('created_at')?->toDateString() ?? now()->toDateString();

        $allToLink = $regularPayments->merge($refundPayments);

        DB::transaction(function () use ($allToLink, $netTotal, $branchId, $staffId, $request, $collectionDate) {
            $deposit = CashDeposit::create([
                'branch_id'       => $branchId,
                'staff_id'        => $staffId,
                'collection_date' => $collectionDate,
                'amount'          => $netTotal,
                'note'            => $request->note,
                'status'          => 'pending',
            ]);

            Payment::whereIn('id', $allToLink->pluck('id'))->update([
                'cash_deposit_id' => $deposit->id,
            ]);
        });

        return back()->with('success', "Settlement of {$netTotal} submitted. Awaiting manager confirmation.");
    }

    /**
     * Manager confirms a settlement → credits Hotel Money and marks payments completed.
     */
    public function confirm(CashDeposit $cashDeposit)
    {
        if ($cashDeposit->isConfirmed()) {
            return back()->with('error', 'This settlement is already confirmed.');
        }

        DB::transaction(function () use ($cashDeposit) {
            $hotelAccount = HotelAccount::where('branch_id', $cashDeposit->branch_id)->first();
            if ($hotelAccount) {
                $staffName = $cashDeposit->staff->name ?? 'Staff';
                $hotelAccount->credit(
                    (float) $cashDeposit->amount,
                    "Cash settlement by {$staffName} (collected {$cashDeposit->collection_date?->format('d M Y')})",
                    $cashDeposit->id,
                    'cash_deposit',
                    Auth::id()
                );
            }

            $cashDeposit->update([
                'status'       => 'confirmed',
                'confirmed_by' => Auth::id(),
                'confirmed_at' => now(),
            ]);

            Payment::whereIn('id', $cashDeposit->payments()->pluck('id'))
                ->update(['status' => 'completed']);
        });

        return redirect()->route('admin.cash-deposits.index')
            ->with('success', 'Settlement confirmed and credited to Hotel Money.');
    }
}
