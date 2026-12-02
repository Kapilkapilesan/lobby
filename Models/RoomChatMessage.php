<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoomChatMessage extends BranchModel
{
    protected $fillable = ['chat_id', 'sender', 'message', 'meta'];

    protected $casts = ['meta' => 'array'];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(RoomChat::class, 'chat_id');
    }
}
