<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class MaintenanceRequestUpdate extends BranchModel
{
    protected $table = 'maintenance_request_updates';

    protected $fillable = [
        'maintenance_request_id',
        'user_id',
        'note',
        'progress',
    ];

    public function maintenanceRequest(): BelongsTo
    {
        return $this->belongsTo(MaintenanceRequest::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
