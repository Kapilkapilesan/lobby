<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoomServiceAssignment extends BranchModel
{
    protected $fillable = [
        'staff_id', 'phone', 'role', 'assignment_type', 'day_of_week',
        'start_date', 'end_date', 'is_active',
    ];

    protected $casts = [
        'is_active'   => 'boolean',
        'day_of_week' => 'integer',
        'start_date'  => 'date',
        'end_date'    => 'date',
    ];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function isOnDutyToday(): bool
    {
        if (!$this->is_active) {
            return false;
        }

        $today = now()->startOfDay();

        return match ($this->assignment_type) {
            'today'      => $this->start_date && $this->start_date->isSameDay($today),
            'date_range' => $this->start_date && $this->end_date
                            && $today->between($this->start_date, $this->end_date),
            'daily'      => true,
            'weekly'     => $this->day_of_week === now()->dayOfWeek,
            default      => false,
        };
    }
}
