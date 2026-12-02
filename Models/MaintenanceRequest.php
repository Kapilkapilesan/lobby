<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaintenanceRequest extends BranchModel
{

    protected $fillable = [
        'branch_id', 'room_id', 'location', 'title', 'description',
        'priority', 'status', 'progress', 'needed_items', 'assigned_to', 'reported_by', 'resolved_at'
    ];

    protected $casts = [
        'resolved_at'  => 'datetime',
        'needed_items' => 'array',
        'progress'     => 'integer',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by');
    }

    public function updates()
    {
        return $this->hasMany(MaintenanceRequestUpdate::class)->orderBy('created_at');
    }
}
