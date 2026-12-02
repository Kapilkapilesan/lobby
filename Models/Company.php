<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Models\Branch;

class Company extends Model
{
    protected $connection = 'mysql'; // always platform DB

    protected $fillable = [
        'name', 'slug', 'custom_domain', 'email', 'phone', 'address', 'country', 'logo',
        'timezone', 'currency', 'status', 'trial_ends_at',
        'db_database', 'db_username', 'db_password', 'db_host', 'db_port',
    ];

    protected $hidden = ['db_password'];

    protected $casts = [
        'trial_ends_at' => 'datetime',
    ];

    public function subscriptions()
    {
        return $this->hasMany(Subscription::class);
    }

    public function activeSubscription()
    {
        return $this->hasOne(Subscription::class)->where('status', 'active')->latest();
    }

    public function isActive(): bool
    {
        return in_array($this->status, ['active', 'trial']);
    }

    public function hasFeature(string $key): bool
    {
        $plan = $this->activeSubscription?->plan;
        return $plan ? $plan->hasFeature($key) : false;
    }

    /** Maximum branches allowed (-1 = unlimited, null = no plan = unlimited). */
    public function maxBranches(): int
    {
        $plan = $this->activeSubscription?->plan;
        return $plan ? (int) $plan->max_branches : -1;
    }

    /** Current branch count for this company. */
    public function branchCount(): int
    {
        return Branch::where('company_id', $this->id)->count();
    }

    /** Whether the company can create another branch. */
    public function canAddBranch(): bool
    {
        $max = $this->maxBranches();
        return $max === -1 || $this->branchCount() < $max;
    }
}
