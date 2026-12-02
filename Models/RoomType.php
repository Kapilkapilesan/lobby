<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoomType extends BranchModel
{
    protected $fillable = [
        'branch_id', 'name', 'max_occupancy', 'description', 'image', 'sort_order',
    ];

    protected $casts = [
        'max_occupancy' => 'integer',
        'sort_order'    => 'integer',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function getImageUrlAttribute(): ?string
    {
        return $this->image ? asset('storage/' . $this->image) : null;
    }
}
