<?php

namespace App\Models;

class Product extends BranchModel
{
    protected $fillable = [
        'branch_id', 'name', 'category', 'cost_price', 'selling_price', 'image',
        'stock_quantity', 'track_stock', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'cost_price'     => 'decimal:2',
        'selling_price'  => 'decimal:2',
        'track_stock'    => 'boolean',
        'is_active'      => 'boolean',
    ];

    public function profit(): float
    {
        return round((float)$this->selling_price - (float)$this->cost_price, 2);
    }

    public function profitMargin(): float
    {
        if ((float)$this->selling_price == 0) return 0;
        return round($this->profit() / (float)$this->selling_price * 100, 1);
    }

    public function bookingProducts()
    {
        return $this->hasMany(BookingProduct::class);
    }
}
