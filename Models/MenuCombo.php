<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MenuCombo extends BranchModel
{
    protected $fillable = [
        'branch_id', 'restaurant_id', 'name', 'description', 'items', 'price', 'image', 'status',
    ];

    protected $casts = [
        'price' => 'decimal:2',
        'items' => 'array',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function restaurant(): BelongsTo
    {
        return $this->belongsTo(Restaurant::class);
    }
}
