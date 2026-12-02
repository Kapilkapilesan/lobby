<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\BranchModel;
use App\Models\RoomChatOrder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Carbon\Carbon;

class Booking extends BranchModel
{

    protected $fillable = [
        'booking_number', 'branch_id', 'customer_id', 'room_id', 'check_in_date', 'checkin_time',
        'check_out_date', 'checkout_time', 'actual_check_in', 'actual_check_out', 'adults', 'children',
        'status', 'channel', 'channel_ref', 'total_amount', 'discount_amount', 'extra_guest_charge', 'price_surcharge',
        'final_amount', 'payment_status', 'special_requests', 'ac_enabled', 'is_short_stay', 'short_stay_hours',
        'room_change_date', 'room_change_carried_charge',
        'group_booking_id', 'assigned_by', 'created_by',
        'cancel_reason',
    ];

    protected $casts = [
        'check_in_date' => 'date',
        'check_out_date' => 'date',
        'room_change_date' => 'date',
        'room_change_carried_charge' => 'decimal:2',
        'actual_check_in' => 'datetime',
        'actual_check_out' => 'datetime',
        'total_amount' => 'decimal:2',
        'discount_amount' => 'decimal:2',
        'extra_guest_charge' => 'decimal:2',
        'price_surcharge'    => 'decimal:2',
        'final_amount' => 'decimal:2',
        'ac_enabled'       => 'boolean',
        'is_short_stay'    => 'boolean',
        'short_stay_hours' => 'integer',
    ];

    protected static function boot(): void
    {
        parent::boot();
        static::creating(function ($booking) {
            if (empty($booking->booking_number)) {
                $booking->booking_number = static::generateBookingNumber();
            }
        });
    }

    public static function generateBookingNumber(): string
    {
        $date   = now()->format('Ymd');
        $prefix = 'BK-' . $date . '-';

        // Use max() on the actual booking number so deleted rows don't
        // produce gaps that fool count(), and concurrent requests can't both
        // read the same count before either has inserted.
        $last = static::where('booking_number', 'like', $prefix . '%')->max('booking_number');
        $seq  = $last ? ((int) substr($last, -4) + 1) : 1;
        $number = $prefix . str_pad($seq, 4, '0', STR_PAD_LEFT);

        // Retry past any collision caused by near-simultaneous requests.
        while (static::where('booking_number', $number)->exists()) {
            $seq++;
            $number = $prefix . str_pad($seq, 4, '0', STR_PAD_LEFT);
        }

        return $number;
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function room(): BelongsTo
    {
        return $this->belongsTo(Room::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function assignedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_by');
    }

    public function groupBooking(): BelongsTo
    {
        return $this->belongsTo(GroupBooking::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }

    public function roomServiceOrders(): HasMany
    {
        return $this->hasMany(RoomServiceOrder::class);
    }

    public function guests(): HasMany
    {
        return $this->hasMany(BookingGuest::class)->orderBy('guest_number');
    }

    public function addonItems(): HasMany
    {
        return $this->hasMany(BookingAddonItem::class)->with('addon');
    }

    public function bookingProducts(): HasMany
    {
        return $this->hasMany(BookingProduct::class)->with('product');
    }

    public function vehicleRentals(): HasMany
    {
        return $this->hasMany(BookingVehicleRental::class)->with('vehicle');
    }

    public function chatOrders(): HasMany
    {
        return $this->hasMany(RoomChatOrder::class);
    }

    public function roomChanges(): HasMany
    {
        return $this->hasMany(BookingRoomChange::class)->orderBy('created_at');
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }

    public function getNightsAttribute(): int
    {
        $from = $this->check_in_date;
        $to   = $this->check_out_date ?? now()->startOfDay();
        return max(1, (int) $from->diffInDays($to));
    }

    public function isOpenEnded(): bool
    {
        return $this->check_out_date === null && !$this->is_short_stay;
    }

    /**
     * For open-ended stays: seconds elapsed since check-in started.
     * Uses actual_check_in if the guest has checked in, otherwise check_in_date + checkin_time.
     */
    public function openEndedStartTimestamp(): int
    {
        if ($this->actual_check_in) {
            return $this->actual_check_in->timestamp;
        }
        $date = \Carbon\Carbon::parse($this->check_in_date);
        if ($this->checkin_time) {
            [$h, $m] = explode(':', $this->checkin_time);
            $date->setTime((int)$h, (int)$m);
        }
        return $date->timestamp;
    }

    /**
     * Current cost for an open-ended stay (min 1 day, increments per full day elapsed).
     */
    public function openEndedCurrentCost(): float
    {
        $elapsed = max(0, now()->timestamp - $this->openEndedStartTimestamp());
        $days    = max(1, (int) ceil($elapsed / 86400));
        $rate    = $this->ac_enabled === false && $this->room->hasAcPricing()
                    ? (float) $this->room->non_ac_price_per_night
                    : (float) $this->room->price_per_night;
        return round($rate * $days, 2);
    }

    public function checkIn(): void
    {
        // Hard guard: prevent double-occupancy regardless of which code path calls this.
        $occupied = static::where('room_id', $this->room_id)
            ->where('id', '!=', $this->id)
            ->where('status', 'checked_in')
            ->exists();

        if ($occupied) {
            throw new \RuntimeException("Room {$this->room->room_number} already has a checked-in guest. Check them out before checking in a new guest.");
        }

        $this->update([
            'status' => 'checked_in',
            'actual_check_in' => now(),
        ]);
        $this->room->update(['status' => 'occupied']);
    }

    public function checkOut(): void
    {
        $this->update([
            'status' => 'checked_out',
            'actual_check_out' => now(),
        ]);
        $this->room->update(['status' => 'housekeeping']);

        // Use room-specific templates if assigned, otherwise fall back to all active templates
        $roomTemplates = $this->room->housekeepingTemplates()->where('is_active', true)->orderBy('sort_order')->orderBy('name')->get();
        $templates = $roomTemplates->isNotEmpty() ? $roomTemplates : HousekeepingTaskTemplate::active()->get();
        if ($templates->isNotEmpty()) {
            $task = HousekeepingTask::create([
                'branch_id'    => $this->branch_id,
                'room_id'      => $this->room_id,
                'booking_id'   => $this->id,
                'title'        => 'Room ' . ($this->room->room_number ?? '') . ' — Post-checkout cleaning',
                'status'       => 'pending',
                'priority'     => 'normal',
                'scheduled_at' => now(),
            ]);
            foreach ($templates as $i => $template) {
                HousekeepingTaskItem::create([
                    'task_id'     => $task->id,
                    'template_id' => $template->id,
                    'title'       => $template->name,
                    'sort_order'  => $i,
                ]);
            }
        }

        // Award loyalty points (1 point per $1 spent)
        $points = (int) $this->final_amount;
        $this->customer->addLoyaltyPoints($points, "Points earned for booking {$this->booking_number}", $this->id);
    }
}
