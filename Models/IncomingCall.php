<?php

namespace App\Models;

use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncomingCall extends BranchModel
{
    protected $fillable = [
        'branch_id',
        'caller_name',
        'phone',
        'purpose',
        'notes',
        'status',
        'customer_id',
        'sms_sent',
        'created_by',
        'registration_token',
        'registration_data',
        'registration_submitted_at',
    ];

    protected $casts = [
        'sms_sent'                  => 'boolean',
        'registration_data'         => 'array',
        'registration_submitted_at' => 'datetime',
    ];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeForBranch($query, $branchId)
    {
        return $query->where('branch_id', $branchId);
    }
}
