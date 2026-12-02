<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Main-DB lookup: token → branch_id + room_id
 * Used by public RoomChatController to configure the correct branch DB connection.
 */
class RoomChatToken extends Model
{
    protected $fillable = ['token', 'branch_id', 'room_id'];

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }
}
