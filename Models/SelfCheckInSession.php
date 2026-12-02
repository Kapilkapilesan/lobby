<?php

namespace App\Models;

class SelfCheckInSession extends BranchModel
{
    protected $table = 'self_checkin_sessions';

    protected $fillable = [
        'branch_id', 'booking_id', 'language', 'conversation_history',
        'id_front_path', 'id_back_path', 'extracted_id_data', 'id_verified',
        'status', 'ip_address', 'completed_at',
    ];

    protected $casts = [
        'conversation_history' => 'array',
        'extracted_id_data'    => 'array',
        'id_verified'          => 'boolean',
        'completed_at'         => 'datetime',
    ];

    public function booking()
    {
        return $this->belongsTo(Booking::class);
    }

    public function appendMessage(string $role, string $content): void
    {
        $history   = $this->conversation_history ?? [];
        $history[] = ['role' => $role, 'content' => $content];
        $this->update(['conversation_history' => $history]);
    }
}
