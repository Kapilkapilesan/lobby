<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CustomerWallet extends BranchModel
{

    protected $fillable = [
        'customer_id', 'balance', 'total_credited', 'total_spent'
    ];

    protected $casts = [
        'balance' => 'decimal:2',
        'total_credited' => 'decimal:2',
        'total_spent' => 'decimal:2',
    ];

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function topUp(float $amount): void
    {
        $this->balance += $amount;
        $this->total_credited += $amount;
        $this->save();
    }

    public function spend(float $amount): void
    {
        $this->balance -= $amount;
        $this->total_spent += $amount;
        $this->save();
    }
}
