<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Staff extends BranchModel
{

    protected $fillable = [
        'user_id', 'branch_id', 'department', 'position', 'salary', 'hire_date', 'status',
        'face_descriptor', 'face_enrolled_at',
    ];

    protected $casts = [
        'hire_date'        => 'date',
        'salary'           => 'decimal:2',
        'face_descriptor'  => 'array',
        'face_enrolled_at' => 'datetime',
    ];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function schedules(): HasMany
    {
        return $this->hasMany(StaffSchedule::class);
    }

    public function documents(): HasMany
    {
        return $this->hasMany(StaffDocument::class);
    }

    public function relatives(): HasMany
    {
        return $this->hasMany(StaffRelative::class);
    }

    public function attendance(): HasMany
    {
        return $this->hasMany(StaffAttendance::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(StaffPayment::class);
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(StaffTask::class);
    }

    public function taskLogs(): HasMany
    {
        return $this->hasMany(StaffTaskLog::class);
    }

    public function activeAttendance()
    {
        return $this->hasOne(StaffAttendance::class)->whereNull('punch_out')->latest('punch_in');
    }
}
