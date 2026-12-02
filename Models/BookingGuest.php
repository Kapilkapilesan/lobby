<?php

namespace App\Models;

use App\Casts\SafeEncrypted;

class BookingGuest extends BranchModel
{
    protected $fillable = [
        'booking_id', 'guest_number', 'name',
        'first_name', 'last_name', 'date_of_birth', 'id_number', 'id_type',
        'nationality', 'address', 'scan_status',
        'id_photo_front', 'id_photo_back',
    ];

    protected $casts = [
        // Sensitive PII — encrypted at rest (SafeEncrypted falls back for legacy plain-text rows)
        'id_number'   => SafeEncrypted::class,
        'nationality' => SafeEncrypted::class,
        'address'     => SafeEncrypted::class,

        // Date fields
        'date_of_birth' => 'date',
    ];

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function getFullNameAttribute(): string
    {
        if ($this->first_name || $this->last_name) {
            return trim($this->first_name . ' ' . $this->last_name);
        }
        return $this->name ?? 'Guest ' . $this->guest_number;
    }
}
