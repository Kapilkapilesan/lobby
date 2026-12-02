<?php

namespace App\Models;

class StaffPayment extends BranchModel
{
    protected $fillable = [
        'staff_id', 'payment_type', 'amount', 'notes',
        'hotel_account_id', 'balance_before', 'balance_after',
        'processed_by', 'payment_month',
    ];

    protected $casts = [
        'amount'         => 'decimal:2',
        'balance_before' => 'decimal:2',
        'balance_after'  => 'decimal:2',
        'payment_month'  => 'date',
    ];

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }

    public function processedBy()
    {
        return $this->belongsTo(User::class, 'processed_by');
    }

    public function hotelAccount()
    {
        return $this->belongsTo(HotelAccount::class);
    }
}
