<?php

namespace App\Models;

class BookingAddonItem extends BranchModel
{
    protected $fillable = [
        'booking_id', 'booking_addon_id', 'quantity', 'unit_price', 'total_price',
    ];

    protected $casts = [
        'unit_price'  => 'decimal:2',
        'total_price' => 'decimal:2',
    ];

    public function addon()
    {
        return $this->belongsTo(BookingAddon::class, 'booking_addon_id');
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }
}
