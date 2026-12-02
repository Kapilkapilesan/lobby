<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoomServiceOrder extends BranchModel
{
    protected $fillable = [
        'booking_id', 'chat_order_id', 'items', 'total_amount', 'status', 'notes',
    ];

    protected $casts = [
        'items'        => 'array',
        'total_amount' => 'decimal:2',
    ];

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function chatOrder(): BelongsTo
    {
        return $this->belongsTo(RoomChatOrder::class, 'chat_order_id');
    }
}
