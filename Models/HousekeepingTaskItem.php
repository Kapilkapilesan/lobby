<?php

namespace App\Models;

use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class HousekeepingTaskItem extends BranchModel
{
    protected $fillable = [
        'task_id', 'template_id', 'title', 'is_completed',
        'completed_at', 'completed_by', 'sort_order',
    ];

    protected $casts = [
        'is_completed' => 'boolean',
        'completed_at' => 'datetime',
    ];

    public function task(): BelongsTo
    {
        return $this->belongsTo(HousekeepingTask::class, 'task_id');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(HousekeepingTaskTemplate::class, 'template_id');
    }

    public function completedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'completed_by');
    }
}
