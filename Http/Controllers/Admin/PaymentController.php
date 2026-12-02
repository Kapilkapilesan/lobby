<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\BranchPaymentMethod;
use App\Models\Customer;
use App\Models\HotelAccount;
use App\Models\Payment;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class PaymentController extends Controller
{
    public function index(Request $request)
    {
        $query = Payment::with(['booking', 'customer', 'processedBy']);

        if ($request->status) {
            $query->where('status', $request->status);
        }
        if ($request->payment_method) {
            $query->where('payment_method', $request->payment_method);
        }
        if ($request->date_from) {
            $query->whereDate('created_at', '>=', $request->date_from);
        }
        if ($request->date_to) {
            $query->whereDate('created_at', '<=', $request->date_to);
        }

        $payments = $query->latest()->paginate(20);
        $totalAmount = $query->where('status', 'completed')->sum('amount');

        return view('admin.payments.index', compact('payments', 'totalAmount'));
    }

    public function create(Request $request)
    {
        $bookings        = Booking::with('customer')->whereIn('status', ['confirmed', 'checked_in'])->get();
        $customers       = Customer::all();
        $selectedBooking = $request->booking_id ? Booking::find($request->booking_id) : null;

        $balanceDue = null;
        if ($selectedBooking) {
            $totalPaid = Payment::where('booking_id', $selectedBooking->id)
                ->where('payment_type', '!=', 'refund')
                ->where(function ($q) {
                    $q->where(function ($q2) {
                        $q2->where('payment_method', '!=', 'cash')
                           ->whereIn('status', ['completed', 'paid_confirmed']);
                    })->orWhere(function ($q2) {
                        $q2->where('payment_method', 'cash')
                           ->whereIn('status', ['pending', 'completed', 'paid_confirmed']);
                    });
                })
                ->sum('amount');
            $balanceDue = max(0, $selectedBooking->final_amount - $totalPaid);
        }

        $branchId        = auth()->user()?->branch_id ?? session('active_branch_id');
        $paymentMethods  = BranchPaymentMethod::where('branch_id', $branchId)
            ->where('is_active', true)
            ->orderBy('sort_order')
            ->get();

        return view('admin.payments.create', compact('bookings', 'customers', 'selectedBooking', 'paymentMethods', 'balanceDue'));
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'booking_id'              => ['nullable', Rule::exists($this->branchConn() . '.bookings', 'id')],
            'customer_id'             => ['required', Rule::exists($this->branchConn() . '.customers', 'id')],
            'payment_type'            => 'required|in:booking,room_service,additional_service,loyalty_topup,refund,expense,petty_cash',
            'amount'                  => 'required|numeric|min:0.01',
            'branch_payment_method_id' => 'nullable|exists:branch_payment_methods,id',
            'payment_method'          => 'required|string',
            'transaction_id'          => 'nullable|string',
            'notes'                   => 'nullable|string',
            'discount_amount'         => 'nullable|numeric|min:0',
            'discount_type'           => 'nullable|in:fixed,percentage',
        ]);

        // Apply discount to booking if provided
        $discountApplied = 0.0;
        if (!empty($validated['booking_id']) && !empty($validated['discount_amount']) && $validated['discount_amount'] > 0) {
            $bookingForDiscount = Booking::find($validated['booking_id']);
            if ($bookingForDiscount) {
                if (($validated['discount_type'] ?? 'fixed') === 'percentage') {
                    $discountApplied = round($bookingForDiscount->total_amount * $validated['discount_amount'] / 100, 2);
                } else {
                    $discountApplied = (float) $validated['discount_amount'];
                }
                $newDiscount = ($bookingForDiscount->discount_amount ?? 0) + $discountApplied;
                $newFinal    = max(0, $bookingForDiscount->total_amount - $newDiscount);
                $bookingForDiscount->update([
                    'discount_amount' => $newDiscount,
                    'final_amount'    => $newFinal,
                ]);
                if ($bookingForDiscount->invoice) {
                    $bookingForDiscount->invoice->update(['total_amount' => $newFinal]);
                }
            }
        }
        unset($validated['discount_amount'], $validated['discount_type']);

        // Resolve bank charge from the selected branch payment method
        $bankCharge   = 0.0;
        $paymentMethod = null;
        if (!empty($validated['branch_payment_method_id'])) {
            $paymentMethod = BranchPaymentMethod::find($validated['branch_payment_method_id']);
            if ($paymentMethod) {
                $bankCharge = $paymentMethod->calculateCharge((float) $validated['amount']);
                $validated['payment_method'] = $paymentMethod->type;
            }
        }
        $netAmount = round((float) $validated['amount'] - $bankCharge, 2);

        $isCash = ($paymentMethod ? $paymentMethod->type : $validated['payment_method']) === 'cash';

        DB::transaction(function () use ($validated, $bankCharge, $netAmount, $paymentMethod, $isCash) {
            // Cash payments stay 'pending' until deposited & confirmed.
            // Non-cash payments are 'completed' immediately.
            $payment = Payment::create([
                ...$validated,
                'bank_charge_amount' => $bankCharge,
                'net_amount'         => $netAmount,
                'status'             => $isCash ? 'pending' : 'completed',
                'processed_by'       => Auth::id(),
            ]);

            // Update booking payment status
            if ($validated['booking_id']) {
                $booking = Booking::find($validated['booking_id']);

                // Cash received counts toward booking balance even before deposit confirmation.
                // Non-cash must be 'completed' to count.
                $totalPaid = Payment::where('booking_id', $booking->id)
                    ->where('payment_type', '!=', 'refund')
                    ->where(function ($q) {
                        $q->where(function ($q2) {
                            // Non-cash: only completed
                            $q2->where('payment_method', '!=', 'cash')
                               ->where('status', 'completed');
                        })->orWhere(function ($q2) {
                            // Cash: pending (received) or completed (deposit confirmed)
                            $q2->where('payment_method', 'cash')
                               ->whereIn('status', ['pending', 'completed']);
                        });
                    })
                    ->sum('amount');

                if ($totalPaid >= $booking->final_amount) {
                    $booking->update(['payment_status' => 'paid']);
                    $booking->invoice?->update(['status' => 'paid', 'paid_at' => now()]);
                } elseif ($totalPaid > 0) {
                    $booking->update(['payment_status' => 'partial']);
                }

                // Only card/bank transfer payments create a pending Hotel Money credit for manager confirmation.
                // Cash payments go to the employee cash deposit queue instead — hotel money is credited
                // only when the admin confirms the employee's cash deposit.
                if ($validated['payment_type'] !== 'refund' && !$isCash) {
                    $hotelAccount = HotelAccount::where('branch_id', $booking->branch_id)->first();
                    if ($hotelAccount) {
                        $methodLabel = $paymentMethod ? $paymentMethod->name : ucfirst($validated['payment_method']);
                        $label = "Payment for booking {$booking->booking_number} via {$methodLabel}";
                        $hotelAccount->recordPendingCredit(
                            (float) $validated['amount'],
                            $bankCharge,
                            $label,
                            $booking->id,
                            'booking',
                            Auth::id(),
                            $payment->id
                        );
                    }
                }
            }
        });

        if (!empty($validated['booking_id'])) {
            return redirect()->route('admin.bookings.show', $validated['booking_id'])->with('success', 'Payment recorded successfully.');
        }
        return redirect()->route('admin.payments.index')->with('success', 'Payment recorded successfully.');
    }

    public function show(Payment $payment)
    {
        $payment->load(['booking', 'customer', 'processedBy']);
        return view('admin.payments.show', compact('payment'));
    }

    public function editPayment(Request $request, Payment $payment)
    {
        if (!$payment->isEditable()) {
            return response()->json(['error' => 'This payment has already been confirmed and cannot be edited.'], 403);
        }

        $validated = $request->validate([
            'amount'                   => 'required|numeric|min:0.01',
            'branch_payment_method_id' => 'nullable|exists:branch_payment_methods,id',
            'payment_method'           => 'required|string',
            'transaction_id'           => 'nullable|string|max:255',
            'notes'                    => 'nullable|string',
        ]);

        // Recalculate bank charge
        $bankCharge    = 0.0;
        $paymentMethod = null;
        if (!empty($validated['branch_payment_method_id'])) {
            $paymentMethod = BranchPaymentMethod::find($validated['branch_payment_method_id']);
            if ($paymentMethod) {
                $bankCharge = $paymentMethod->calculateCharge((float) $validated['amount']);
                $validated['payment_method'] = $paymentMethod->type;
            }
        }
        $netAmount = round((float) $validated['amount'] - $bankCharge, 2);

        // Build change log
        $fields  = ['amount', 'payment_method', 'transaction_id', 'notes'];
        $changes = [];
        foreach ($fields as $field) {
            $oldVal = (string) ($payment->$field ?? '');
            $newVal = (string) ($validated[$field] ?? '');
            if ($oldVal !== $newVal) {
                $changes[$field] = ['from' => $oldVal, 'to' => $newVal];
            }
        }
        if ((string) $payment->bank_charge_amount !== (string) $bankCharge) {
            $changes['bank_charge_amount'] = ['from' => (string) $payment->bank_charge_amount, 'to' => (string) $bankCharge];
        }

        if (!empty($changes)) {
            $history   = $payment->edit_history ?? [];
            $history[] = [
                'edited_by'   => Auth::id(),
                'editor_name' => Auth::user()->name ?? 'Unknown',
                'edited_at'   => now()->toDateTimeString(),
                'changes'     => $changes,
            ];
            $validated['edit_history'] = $history;
        }

        DB::transaction(function () use ($payment, $validated, $bankCharge, $netAmount) {
            $payment->update(array_merge($validated, [
                'bank_charge_amount' => $bankCharge,
                'net_amount'         => $netAmount,
            ]));

            // Keep hotel transaction amount in sync
            $transaction = \App\Models\HotelTransaction::where('payment_id', $payment->id)
                ->whereNull('confirmed_at')
                ->first();
            if ($transaction) {
                $transaction->update([
                    'gross_amount'  => (float) $validated['amount'],
                    'charge_amount' => $bankCharge,
                    'net_amount'    => $netAmount,
                ]);
            }

            // Keep booking payment_status in sync if this is a booking payment
            if ($payment->booking_id) {
                $booking   = Booking::find($payment->booking_id);
                $totalPaid = Payment::where('booking_id', $booking->id)
                    ->where('payment_type', '!=', 'refund')
                    ->where(function ($q) {
                        $q->where(function ($q2) {
                            $q2->where('payment_method', '!=', 'cash')->where('status', 'completed');
                        })->orWhere(function ($q2) {
                            $q2->where('payment_method', 'cash')->whereIn('status', ['pending', 'completed']);
                        });
                    })->sum('amount');

                if ($totalPaid >= $booking->final_amount) {
                    $booking->update(['payment_status' => 'paid']);
                    $booking->invoice?->update(['status' => 'paid', 'paid_at' => now()]);
                } elseif ($totalPaid > 0) {
                    $booking->update(['payment_status' => 'partial']);
                } else {
                    $booking->update(['payment_status' => 'unpaid']);
                }
            }
        });

        return response()->json([
            'success' => true,
            'payment' => $payment->fresh()->load('processedBy'),
        ]);
    }

    public function refund(Request $request, Payment $payment)
    {
        $request->validate(['notes' => 'nullable|string']);

        if ($payment->status !== 'completed') {
            return back()->with('error', 'Only completed payments can be refunded.');
        }

        DB::transaction(function () use ($payment, $request) {
            $payment->update(['status' => 'refunded']);

            // Create refund payment record
            Payment::create([
                'booking_id' => $payment->booking_id,
                'customer_id' => $payment->customer_id,
                'payment_type' => 'refund',
                'amount' => $payment->amount,
                'payment_method' => $payment->payment_method,
                'status' => 'completed',
                'notes' => $request->notes ?? "Refund for payment #{$payment->id}",
                'processed_by' => Auth::id(),
            ]);

            // Debit hotel account if applicable
            if ($payment->booking_id) {
                $booking = Booking::find($payment->booking_id);
                $hotelAccount = HotelAccount::where('branch_id', $booking->branch_id)->first();
                $hotelAccount?->debit(
                    $payment->amount,
                    "Refund for booking {$booking->booking_number}",
                    $booking->id,
                    'booking',
                    Auth::id()
                );

                $booking->update(['payment_status' => 'refunded']);
            }
        });

        return back()->with('success', 'Payment refunded successfully.');
    }

    public function generateInvoice(Booking $booking)
    {
        $invoice = $booking->invoice;
        if (!$invoice) {
            return back()->with('error', 'No invoice found for this booking.');
        }
        $booking->load(['customer', 'room', 'branch', 'payments', 'addonItems.addon', 'bookingProducts.product', 'vehicleRentals.vehicle', 'roomServiceOrders', 'chatOrders']);
        return view('admin.payments.invoice', compact('booking', 'invoice'));
    }
}
