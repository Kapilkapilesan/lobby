<?php

namespace App\Models;

class BookingProduct extends BranchModel
{
    protected $fillable = [
        'booking_id', 'product_id', 'quantity',
        'cost_price', 'selling_price', 'total_cost', 'total_selling',
    ];

    protected $casts = [
        'cost_price'    => 'decimal:2',
        'selling_price' => 'decimal:2',
        'total_cost'    => 'decimal:2',
        'total_selling' => 'decimal:2',
    ];

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function profit(): float
    {
        return round((float)$this->total_selling - (float)$this->total_cost, 2);
    }
}
