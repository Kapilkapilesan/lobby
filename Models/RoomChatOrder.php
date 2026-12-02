<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RoomChatOrder extends BranchModel
{
    protected $fillable = [
        'chat_id',
        'booking_id',
        'order_type',
        'items',
        'total_amount',
        'status',
        'notes',
        'custom_description',
        'staff_price',
        'guest_confirmed',
    ];

    protected $casts = [
        'items'           => 'array',
        'total_amount'    => 'decimal:2',
        'staff_price'     => 'decimal:2',
        'guest_confirmed' => 'boolean',
    ];

    public function chat(): BelongsTo
    {
        return $this->belongsTo(RoomChat::class, 'chat_id');
    }

    public function booking(): BelongsTo
    {
        return $this->belongsTo(Booking::class);
    }

    public function isPending(): bool
    {
        return $this->status === 'pending';
    }

    public function isCustom(): bool
    {
        return $this->order_type === 'custom';
    }

    public function isAwaitingGuestConfirmation(): bool
    {
        return $this->status === 'awaiting_confirmation';
    }

    public function itemsSummary(): string
    {
        if ($this->isCustom()) {
            return $this->custom_description ?? 'Custom request';
        }

        return collect($this->items)
            ->map(fn($i) => ($i['name'] ?? 'Item') . ' ×' . ($i['quantity'] ?? 1))
            ->join(', ');
    }
}
