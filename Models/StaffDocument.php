<?php

namespace App\Models;

use Illuminate\Support\Facades\Storage;

class StaffDocument extends BranchModel
{
    protected $fillable = ['staff_id', 'type', 'file_path'];

    public static array $types = [
        'id_card_front'   => 'ID Card — Front',
        'id_card_back'    => 'ID Card — Back',
        'police_clearance' => 'Police Clearance',
    ];

    public function staff()
    {
        return $this->belongsTo(Staff::class);
    }

    public function getUrlAttribute(): string
    {
        return Storage::url($this->file_path);
    }
}
