<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class StaffTask extends BranchModel
{
    protected $fillable = [
        'staff_id',
        'title',
        'description',
        'category',
        'priority',
        'time_due',
        'shift',
        'days_of_week',
        'is_recurring',
        'specific_date',
        'is_active',
        'created_by',
    ];

    protected $casts = [
        'days_of_week'  => 'array',
        'is_recurring'  => 'boolean',
        'is_active'     => 'boolean',
        'specific_date' => 'date',
    ];

    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class);
    }

    public function logs(): HasMany
    {
        return $this->hasMany(StaffTaskLog::class, 'staff_task_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    /**
     * Check if this task runs on a specific date.
     */
    public function runsOnDate(Carbon|string $date): bool
    {
        $cDate = $date instanceof Carbon ? $date : Carbon::parse($date);

        if (!$this->is_recurring) {
            return $this->specific_date && $this->specific_date->format('Y-m-d') === $cDate->format('Y-m-d');
        }

        $dayKey = strtolower($cDate->format('D')); // 'mon', 'tue', etc.
        $fullDay = strtolower($cDate->format('l')); // 'monday', 'tuesday', etc.

        $days = is_array($this->days_of_week) ? array_map('strtolower', $this->days_of_week) : [];

        return in_array($dayKey, $days, true) || in_array($fullDay, $days, true);
    }

    /**
     * Get the log entry for a specific date from relation or query.
     */
    public function logForDate(string $date): ?StaffTaskLog
    {
        if ($this->relationLoaded('logs')) {
            return $this->logs->first(function ($l) use ($date) {
                $d = $l->date instanceof Carbon ? $l->date->format('Y-m-d') : substr((string)$l->date, 0, 10);
                return $d === $date;
            });
        }

        return $this->logs()->whereDate('date', $date)->first();
    }

    /**
     * Effective status on a given date (defaults to 'pending' if no log exists).
     */
    public function statusOnDate(string $date): string
    {
        $log = $this->logForDate($date);
        return $log ? $log->status : 'pending';
    }

    /**
     * Human readable display for days of week.
     */
    public function getDaysDisplayAttribute(): string
    {
        if (!$this->is_recurring) {
            return $this->specific_date ? $this->specific_date->format('M d, Y') : 'One-time';
        }

        if (empty($this->days_of_week)) {
            return 'Everyday';
        }

        $map = [
            'mon' => 'Mon', 'monday' => 'Mon',
            'tue' => 'Tue', 'tuesday' => 'Tue',
            'wed' => 'Wed', 'wednesday' => 'Wed',
            'thu' => 'Thu', 'thursday' => 'Thu',
            'fri' => 'Fri', 'friday' => 'Fri',
            'sat' => 'Sat', 'saturday' => 'Sat',
            'sun' => 'Sun', 'sunday' => 'Sun',
        ];

        $days = array_map(fn($d) => $map[strtolower($d)] ?? ucfirst($d), $this->days_of_week);

        if (count($days) === 7) {
            return 'Every day';
        }
        if (count($days) === 5 && !in_array('Sat', $days) && !in_array('Sun', $days)) {
            return 'Weekdays (Mon-Fri)';
        }
        if (count($days) === 2 && in_array('Sat', $days) && in_array('Sun', $days)) {
            return 'Weekends (Sat-Sun)';
        }

        return implode(', ', $days);
    }
}
