<?php

namespace App\Models;

class StaffRelative extends BranchModel
{
    protected $fillable = ['staff_id', 'name', 'relationship', 'phone'];

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }
}
