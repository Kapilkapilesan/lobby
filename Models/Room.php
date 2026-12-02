<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Room extends BranchModel
{

    protected $fillable = [
        'branch_id', 'room_number', 'room_type', 'floor', 'capacity',
        'price_per_night', 'non_ac_price_per_night',
        'short_stay_enabled', 'short_stay_rates',
        'status', 'amenities', 'description', 'images',
    ];

    protected $casts = [
        'amenities'           => 'array',
        'images'              => 'array',
        'short_stay_rates'    => 'array',
        'short_stay_enabled'  => 'boolean',
        'price_per_night'     => 'decimal:2',
        'non_ac_price_per_night' => 'decimal:2',
    ];

    public function hasAcPricing(): bool
    {
        return $this->non_ac_price_per_night !== null;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function housekeepingTasks(): HasMany
    {
        return $this->hasMany(HousekeepingTask::class);
    }

    public function housekeepingTemplates(): BelongsToMany
    {
        return $this->belongsToMany(HousekeepingTaskTemplate::class, 'room_housekeeping_templates', 'room_id', 'template_id');
    }

    public function maintenanceRequests(): HasMany
    {
        return $this->hasMany(MaintenanceRequest::class);
    }

    public function energyLogs(): HasMany
    {
        return $this->hasMany(EnergyLog::class);
    }

    public function isAvailable(string $checkIn, string $checkOut): bool
    {
        // Maintenance rooms are never bookable regardless of dates.
        // Housekeeping rooms are also blocked — they are mid-clean and not ready.
        if (in_array($this->status, ['maintenance', 'housekeeping'])) {
            return false;
        }

        // For 'available' and 'occupied' rooms use a pure date-overlap check.
        //
        // An occupied room whose current guest is overstaying (their original
        // check_out_date is in the past and they have NOT extended it) will NOT
        // produce an overlap with a new booking that starts on or after that
        // original checkout date, because:
        //   existing.check_out_date (e.g. Apr 10) > new.check_in (e.g. Apr 13) → FALSE
        // so no conflict row is found and the room shows as bookable.
        //
        // If the guest DID extend (check_out_date pushed to Apr 15), the overlap
        // check fires as normal and blocks the new reservation until that date.
        //
        // Same-day turnover rule: '<' (not '<=') on check_in_date means a guest
        // checking out Apr 4 does not block a new check-in on Apr 4.
        return !$this->bookings()
            ->whereIn('status', ['reserved', 'confirmed', 'checked_in'])
            ->where('check_in_date', '<', $checkOut)
            ->where(function ($q) use ($checkIn) {
                $q->whereNull('check_out_date')
                  ->orWhere('check_out_date', '>', $checkIn);
            })->exists();
    }

    public function conflictingBooking(string $checkIn, ?string $checkOut, ?int $excludeBookingId = null): ?\App\Models\Booking
    {
        $endDate = $checkOut ?? '9999-12-31';

        return $this->bookings()
            ->with('customer')
            ->whereIn('status', ['reserved', 'confirmed', 'checked_in'])
            ->where('check_in_date', '<', $endDate)
            ->where(function ($q) use ($checkIn) {
                $q->whereNull('check_out_date')
                  ->orWhere('check_out_date', '>', $checkIn);
            })
            ->when($excludeBookingId, fn($q) => $q->where('id', '!=', $excludeBookingId))
            ->first();
    }
}
