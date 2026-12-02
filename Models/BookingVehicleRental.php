<?php

namespace App\Models;

class BookingVehicleRental extends BranchModel
{
    protected $fillable = [
        'booking_id', 'vehicle_rental_id', 'days', 'unit_price', 'total_price', 'notes',
    ];

    protected $casts = [
        'unit_price'  => 'decimal:2',
        'total_price' => 'decimal:2',
    ];

    public function vehicle()
    {
        return $this->belongsTo(VehicleRental::class, 'vehicle_rental_id');
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }
}
