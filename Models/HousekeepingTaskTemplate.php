<?php

namespace App\Models;

use App\Models\BranchModel;

class HousekeepingTaskTemplate extends BranchModel
{
    protected $fillable = ['name', 'description', 'is_active', 'sort_order'];

    protected $casts = ['is_active' => 'boolean'];

    public function scopeActive($query)
    {
        return $query->where('is_active', true)->orderBy('sort_order')->orderBy('name');
    }
}
