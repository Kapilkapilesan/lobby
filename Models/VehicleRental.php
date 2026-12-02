<?php

namespace App\Models;

class VehicleRental extends BranchModel
{
    protected $fillable = [
        'branch_id', 'name', 'type', 'description',
        'price_per_day', 'image', 'is_active', 'sort_order',
    ];

    protected $casts = [
        'price_per_day' => 'decimal:2',
        'is_active'     => 'boolean',
    ];

    public static array $types = [
        'car'           => 'Car',
        'bike'          => 'Bike',
        'three_wheeler' => '3-Wheeler',
    ];

    public function typeLabel(): string
    {
        return self::$types[$this->type] ?? $this->type;
    }
}
