<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HotelAccount extends BranchModel
{

    protected $fillable = [
        'branch_id', 'account_name', 'balance', 'total_credits', 'total_debits'
    ];

    protected $casts = [
        'balance' => 'decimal:2',
        'total_credits' => 'decimal:2',
        'total_debits' => 'decimal:2',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    /**
     * Get or create the Hotel Money account for a branch.
     */
    public static function forBranch(int $branchId): self
    {
        return static::firstOrCreate(
            ['branch_id' => $branchId],
            ['account_name' => 'Hotel Money', 'balance' => 0, 'total_credits' => 0, 'total_debits' => 0]
        );
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(HotelTransaction::class);
    }

    public function credit(float $amount, string $description, ?int $referenceId = null, ?string $referenceType = null, int $createdBy = 1): void
    {
        $this->balance += $amount;
        $this->total_credits += $amount;
        $this->save();

        $this->transactions()->create([
            'type'           => 'credit',
            'amount'         => $amount,
            'bank_charge_amount' => 0,
            'net_amount'     => $amount,
            'description'    => $description,
            'reference_id'   => $referenceId,
            'reference_type' => $referenceType,
            'balance_after'  => $this->balance,
            'created_by'     => $createdBy,
            'confirmed_at'   => now(),
        ]);
    }

    /**
     * Record a pending credit that doesn't affect the balance until confirmed.
     * Used for booking payments that need manual confirmation.
     */
    public function recordPendingCredit(float $amount, float $bankCharge, string $description, ?int $referenceId = null, ?string $referenceType = null, int $createdBy = 1, ?int $paymentId = null): void
    {
        $netAmount = round($amount - $bankCharge, 2);

        $this->transactions()->create([
            'payment_id'         => $paymentId,
            'type'               => 'credit',
            'amount'             => $amount,
            'bank_charge_amount' => $bankCharge,
            'net_amount'         => $netAmount,
            'description'        => $description,
            'reference_id'       => $referenceId,
            'reference_type'     => $referenceType,
            'balance_after'      => $this->balance, // unchanged until confirmed
            'created_by'         => $createdBy,
            // confirmed_at intentionally null — pending
        ]);
    }

    /**
     * Record a pending refund debit that needs manager confirmation before hitting the balance.
     * Used for guest refunds initiated at check-in cancellation.
     */
    public function recordPendingRefund(float $amount, string $description, ?int $referenceId = null, int $createdBy = 1, ?int $paymentId = null): void
    {
        $this->transactions()->create([
            'payment_id'     => $paymentId,
            'type'           => 'debit',
            'amount'         => $amount,
            'net_amount'     => $amount,
            'description'    => $description,
            'reference_id'   => $referenceId,
            'reference_type' => 'refund',
            'balance_after'  => $this->balance, // unchanged until confirmed
            'created_by'     => $createdBy,
            // confirmed_at intentionally null — pending manager approval
        ]);
    }

    public function debit(float $amount, string $description, ?int $referenceId = null, ?string $referenceType = null, int $createdBy = 1): void
    {
        $this->balance -= $amount;
        $this->total_debits += $amount;
        $this->save();

        $this->transactions()->create([
            'type' => 'debit',
            'amount' => $amount,
            'description' => $description,
            'reference_id' => $referenceId,
            'reference_type' => $referenceType,
            'balance_after' => $this->balance,
            'created_by' => $createdBy,
        ]);
    }
}
