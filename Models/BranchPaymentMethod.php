<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BranchPaymentMethod extends Model
{
    protected $connection = 'mysql';

    protected $fillable = [
        'branch_id',
        'name',
        'type',
        'is_active',
        'has_bank_charge',
        'bank_charge_type',
        'bank_charge_value',
        'sort_order',
    ];

    protected $casts = [
        'is_active'       => 'boolean',
        'has_bank_charge' => 'boolean',
        'bank_charge_value' => 'decimal:2',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class, 'branch_id');
    }

    /**
     * Calculate the bank/card charge amount for a given transaction amount.
     */
    public function calculateCharge(float $amount): float
    {
        if (! $this->has_bank_charge || ! $this->bank_charge_type || $this->bank_charge_value === null) {
            return 0.0;
        }

        if ($this->bank_charge_type === 'percentage') {
            return round($amount * ($this->bank_charge_value / 100), 2);
        }

        // fixed
        return round((float) $this->bank_charge_value, 2);
    }
}
