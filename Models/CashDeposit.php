<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CashDeposit extends BranchModel
{
    protected $fillable = [
        'branch_id', 'staff_id', 'collection_date', 'amount', 'note',
        'status', 'confirmed_by', 'confirmed_at',
    ];

    protected $casts = [
        'amount'          => 'decimal:2',
        'collection_date' => 'date',
        'confirmed_at'    => 'datetime',
    ];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(User::class, 'staff_id');
    }

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function isConfirmed(): bool
    {
        return $this->confirmed_at !== null;
    }
}
