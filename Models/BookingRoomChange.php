<?php

namespace App\Models;

class BookingRoomChange extends BranchModel
{
    protected $fillable = [
        'booking_id',
        'from_room_id',
        'to_room_id',
        'changed_by',
        'status_at_change',
        'reason',
    ];

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function fromRoom()
    {
        return $this->belongsTo(Room::class, 'from_room_id');
    }

    public function toRoom()
    {
        return $this->belongsTo(Room::class, 'to_room_id');
    }

    public function changedBy()
    {
        return $this->belongsTo(User::class, 'changed_by');
    }
}
