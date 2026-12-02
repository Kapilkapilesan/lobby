<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class RoomChat extends BranchModel
{
    protected $fillable = [
        'token',
        'room_id',
        'branch_id',
        'booking_id',
        'guest_name',
        'verified',
        'last_message_at',
    ];

    protected $casts = [
        'verified'        => 'boolean',
        'last_message_at' => 'datetime',
    ];

    public function messages(): HasMany
    {
        return $this->hasMany(RoomChatMessage::class, 'chat_id')->orderBy('created_at');
    }
}
