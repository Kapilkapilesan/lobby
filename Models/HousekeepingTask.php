<?php

namespace App\Models;

use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class HousekeepingTask extends BranchModel
{
    protected $fillable = [
        'branch_id', 'room_id', 'assigned_to', 'task_type', 'title',
        'template_id', 'booking_id', 'status', 'priority', 'notes',
        'scheduled_at', 'completed_at', 'confirmed_at', 'confirmed_by',
    ];

    protected $casts = [
        'scheduled_at' => 'datetime',
        'completed_at' => 'datetime',
        'confirmed_at' => 'datetime',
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

    public function confirmedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'confirmed_by');
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(HousekeepingTaskTemplate::class, 'template_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function items(): HasMany
    {
        return $this->hasMany(HousekeepingTaskItem::class, 'task_id')->orderBy('sort_order')->orderBy('id');
    }

    /** Display label: prefer explicit title, fall back to task_type */
    public function getDisplayTitleAttribute(): string
    {
        return $this->title ?: ucwords(str_replace('_', ' ', $this->task_type ?? 'Task'));
    }

    /** True when every checklist item is ticked (or there are no items) */
    public function allItemsCompleted(): bool
    {
        $items = $this->items;
        return $items->isNotEmpty() && $items->every(fn($i) => $i->is_completed);
    }
}
