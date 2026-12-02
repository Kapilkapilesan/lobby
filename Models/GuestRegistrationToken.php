<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Main-DB lookup table: maps a registration token to the branch that issued it.
 * Used by GuestRegistrationController to configure the correct branch DB
 * connection before querying IncomingCall (which lives in the branch DB).
 */
class GuestRegistrationToken extends Model
{
    protected $fillable = ['token', 'branch_id'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
