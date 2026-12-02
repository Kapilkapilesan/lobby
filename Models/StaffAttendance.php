<?php

namespace App\Models;

class StaffAttendance extends BranchModel
{
    protected $table = 'staff_attendance';

    protected $fillable = [
        'staff_id', 'date', 'punch_in', 'punch_out', 'duration_minutes', 'status', 'notes', 'created_by',
        'face_photo_in', 'face_photo_out',
    ];

    protected $casts = [
        'date'      => 'date',
        'punch_in'  => 'datetime',
        'punch_out' => 'datetime',
    ];

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }

    public function createdBy()
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function getDurationFormattedAttribute(): string
    {
        if (!$this->duration_minutes) {
            return '—';
        }
        $h = intdiv($this->duration_minutes, 60);
        $m = $this->duration_minutes % 60;
        return "{$h}h {$m}m";
    }

    public function isOpen(): bool
    {
        return $this->punch_out === null;
    }
}
