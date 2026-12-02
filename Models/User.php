<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public function getConnectionName(): string
    {
        // Use the company DB when serving a tenant request, central DB otherwise.
        return app()->bound('current_company') ? 'company' : 'mysql';
    }

    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
        'role',
        'branch_id',
        'permissions',
    ];

    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password'          => 'hashed',
            'permissions'       => 'array',
        ];
    }

    /**
     * Check if user has access to a given module.
     * Admins and managers always have full access.
     * Branch staff are restricted to their assigned permissions.
     */
    public function hasPermission(string $module): bool
    {
        if ($this->isAdminOrManager()) {
            return true;
        }

        $perms = $this->permissions ?? [];
        return in_array($module, $perms);
    }

    public function branch(): BelongsTo
    {
        return $this->belongsTo(Branch::class);
    }

    public function staff(): HasOne
    {
        return $this->hasOne(Staff::class);
    }

    public function isSuperAdmin(): bool
    {
        return $this->role === 'super_admin';
    }

    public function isAdmin(): bool
    {
        return in_array($this->role, ['super_admin', 'branch_admin', 'admin']);
    }

    public function isManager(): bool
    {
        return in_array($this->role, ['branch_manager', 'manager']);
    }

    public function isStaff(): bool
    {
        return in_array($this->role, ['branch_staff', 'staff']);
    }

    public function isAdminOrManager(): bool
    {
        return in_array($this->role, ['super_admin', 'company_admin', 'branch_admin', 'branch_manager', 'admin', 'manager']);
    }

    public function canAccessBranch(int $branchId): bool
    {
        if ($this->role === 'super_admin') {
            return true;
        }
        return $this->branch_id === $branchId;
    }
}
