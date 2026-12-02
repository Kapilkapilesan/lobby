<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Plan extends Model
{
    protected $connection = 'mysql'; // always platform DB

    protected $fillable = [
        'name', 'slug', 'price_monthly', 'price_yearly',
        'max_branches', 'max_users', 'max_rooms', 'features', 'is_active',
    ];

    protected $casts = [
        'features' => 'array',
        'is_active' => 'boolean',
        'price_monthly' => 'decimal:2',
        'price_yearly' => 'decimal:2',
    ];

    /** All features the platform currently supports (key => label). */
    public static function availableFeatures(): array
    {
        return [
            'id_scan'             => 'AI ID Card Scan — auto-fill customer details from ID photo',
            'ai_pricing'          => 'AI Dynamic Pricing — suggest optimal room prices based on demand',
            'face_id_attendance'  => 'Face ID Attendance — staff clock in/out using AI face recognition',
            'room_qr'             => 'Room QR Chat — AI-powered in-room chat via QR code for orders & requests',
            'self_checkin_kiosk'  => 'AI Self Check-In Kiosk — guests check in themselves with voice assistant & ID scan (English, Tamil, Sinhala)',
            'restaurant_menu'     => 'Restaurant & Menu Management — create restaurants with dish menus, combos, categories, and staff ordering',
            'vehicle_rental'      => 'Vehicle Rentals — offer car, bike, and 3-wheeler rentals to guests with per-booking tracking and QR chat ordering',
        ];
    }

    public function hasFeature(string $key): bool
    {
        return in_array($key, $this->features ?? [], true);
    }

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }
}
