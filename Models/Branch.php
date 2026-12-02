<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;
use App\Models\BranchPaymentMethod;

class Branch extends Model
{
    protected $connection = 'mysql'; // always use central DB

    protected $fillable = [
        'company_id', 'name', 'address', 'city', 'country', 'phone', 'email', 'status', 'manager_id',
        'db_database', 'db_username', 'db_password', 'db_host', 'db_port',
        'logo', 'invoice_logo', 'panel_background', 'login_slide_images', 'theme_color', 'sidebar_color_1', 'sidebar_color_2', 'sidebar_link_color', 'website', 'currency', 'default_checkin_time', 'default_checkout_time', 'late_checkout_grace_hours', 'post_checkin_cancel_window_minutes', 'terms_and_conditions', 'room_service_enabled',
    ];

    protected $hidden = [
        'db_password',
    ];

    protected $casts = [
        'room_service_enabled'  => 'boolean',
        'login_slide_images'    => 'array',
    ];

    public function getConnectionName()
    {
        return 'mysql'; // always use central DB
    }

    /**
     * Automatically scope all Branch queries to the current company
     * when running inside a tenant (company subdomain) request.
     * Platform admin requests (no current_company) see all branches.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('company', function (Builder $query) {
            $company = app()->bound('current_company') ? app('current_company') : null;
            if ($company) {
                $query->where('company_id', $company->id);
            }
        });
    }

    public function getSlugAttribute(): string
    {
        return Str::slug($this->name);
    }

    public function manager(): BelongsTo
    {
        return $this->belongsTo(User::class, 'manager_id');
    }

    public function paymentMethods(): HasMany
    {
        return $this->hasMany(BranchPaymentMethod::class, 'branch_id');
    }

    // Branch-specific tables live in the branch database, not the central DB.
    // Use BranchDatabaseManager::configureBranchConnection() before querying them.
}
