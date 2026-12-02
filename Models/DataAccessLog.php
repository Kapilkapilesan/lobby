<?php

namespace App\Models;

class DataAccessLog extends BranchModel
{
    protected $fillable = [
        'customer_id', 'user_id', 'user_name', 'action', 'description', 'ip_address', 'user_agent',
    ];

    public function customer()
    {
        return $this->belongsTo(Customer::class);
    }

    public static function record(string $action, ?int $customerId = null, ?string $description = null): void
    {
        $user = auth()->user();
        static::create([
            'customer_id' => $customerId,
            'user_id'     => $user?->id,
            'user_name'   => $user?->name,
            'action'      => $action,
            'description' => $description,
            'ip_address'  => request()->ip(),
            'user_agent'  => substr(request()->userAgent() ?? '', 0, 255),
        ]);
    }
}
