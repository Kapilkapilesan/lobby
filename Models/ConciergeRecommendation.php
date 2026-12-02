<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConciergeRecommendation extends BranchModel
{

    protected $fillable = [
        'branch_id', 'title', 'category', 'description', 'address',
        'rating', 'price_range', 'image', 'status'
    ];

    protected $casts = [
        'rating' => 'decimal:1',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
