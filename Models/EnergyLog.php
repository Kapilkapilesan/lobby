<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class EnergyLog extends BranchModel
{

    protected $fillable = [
        'branch_id', 'room_id', 'device_type', 'reading', 'unit', 'date', 'notes'
    ];

    protected $casts = [
        'date' => 'date',
        'reading' => 'decimal:2',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }
}
