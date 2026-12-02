<?php

namespace App\Models;

class BookingAddon extends BranchModel
{
    protected $fillable = ['branch_id', 'name', 'price', 'image', 'is_active', 'sort_order'];

    protected $casts = [
        'price'     => 'decimal:2',
        'is_active' => 'boolean',
    ];

    public function isFree(): bool
    {
        return (float) $this->price === 0.0;
    }
}
