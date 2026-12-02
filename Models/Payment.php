<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Payment extends BranchModel
{

    protected $fillable = [
        'booking_id', 'customer_id', 'payment_type', 'amount', 'bank_charge_amount',
        'net_amount', 'payment_method', 'branch_payment_method_id', 'cash_deposit_id',
        'transaction_id', 'status', 'notes', 'processed_by', 'edit_history',
    ];

    protected $casts = [
        'amount'             => 'decimal:2',
        'bank_charge_amount' => 'decimal:2',
        'net_amount'         => 'decimal:2',
        'edit_history'       => 'array',
    ];

    /** A payment may be edited only before it is confirmed in Hotel Money. */
    public function isEditable(): bool
    {
        // Already confirmed (non-cash) or refunded — never editable
        if (in_array($this->status, ['paid_confirmed', 'refunded', 'failed'])) {
            return false;
        }
        // Cash payments are confirmed when linked to a cash deposit
        if ($this->payment_method === 'cash' && $this->cash_deposit_id) {
            return false;
        }
        return true;
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function processedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function hotelTransactions(): HasMany
    {
        return $this->hasMany(HotelTransaction::class, 'payment_id');
    }
}
