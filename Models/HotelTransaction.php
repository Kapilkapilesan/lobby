<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HotelTransaction extends BranchModel
{

    protected $fillable = [
        'hotel_account_id', 'payment_id', 'type', 'amount', 'bank_charge_amount', 'net_amount',
        'description', 'reference_id', 'reference_type', 'balance_after',
        'created_by', 'confirmed_at', 'confirmed_by',
    ];

    protected $casts = [
        'amount'             => 'decimal:2',
        'bank_charge_amount' => 'decimal:2',
        'net_amount'         => 'decimal:2',
        'balance_after'      => 'decimal:2',
        'confirmed_at'       => 'datetime',
    ];

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }

    public function account(): BelongsTo
    {
        return $this->belongsTo(HotelAccount::class, 'hotel_account_id');
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
