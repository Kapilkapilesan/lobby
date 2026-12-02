<?php

namespace App\Models;

use App\Casts\SafeEncrypted;
use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Customer extends BranchModel
{

    protected $fillable = [
        'user_id', 'first_name', 'last_name', 'email', 'phone', 'address',
        'id_type', 'id_number', 'id_photo_front', 'id_photo_back', 'nationality', 'date_of_birth',
        'gender', 'loyalty_points', 'preferences', 'is_anonymized', 'anonymized_at', 'data_retention_note',
    ];

    protected $casts = [
        // Searchable fields — kept plain (needed for SQL LIKE queries)
        // first_name, last_name, email, phone

        // Sensitive PII — encrypted at rest (SafeEncrypted falls back for legacy plain-text rows)
        'email'          => SafeEncrypted::class,
        'address'        => SafeEncrypted::class,
        'id_number'      => SafeEncrypted::class,
        'nationality'    => SafeEncrypted::class,
        'preferences'    => 'array',

        // Date fields
        'date_of_birth'  => 'date',

        // Privacy flags
        'is_anonymized'  => 'boolean',
        'anonymized_at'  => 'datetime',
    ];

    public function dataAccessLogs()
    {
        return $this->hasMany(DataAccessLog::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function wallet(): HasOne
    {
        return $this->hasOne(CustomerWallet::class);
    }

    public function loyaltyTransactions(): HasMany
    {
        return $this->hasMany(LoyaltyTransaction::class);
    }

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function supportTickets(): HasMany
    {
        return $this->hasMany(SupportTicket::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function getFullNameAttribute(): string
    {
        return "{$this->first_name} {$this->last_name}";
    }

    public function addLoyaltyPoints(int $points, string $description, ?int $bookingId = null): void
    {
        $this->increment('loyalty_points', $points);
        $this->loyaltyTransactions()->create([
            'points' => $points,
            'type' => 'earned',
            'description' => $description,
            'booking_id' => $bookingId,
        ]);
    }

    public function redeemLoyaltyPoints(int $points, string $description, ?int $bookingId = null): void
    {
        $this->decrement('loyalty_points', $points);
        $this->loyaltyTransactions()->create([
            'points' => -$points,
            'type' => 'redeemed',
            'description' => $description,
            'booking_id' => $bookingId,
        ]);
    }
}
