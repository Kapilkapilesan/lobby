<?php

namespace App\Models;

use Illuminate\Support\Facades\Crypt;

class ChannelIntegration extends BranchModel
{
    protected $fillable = [
        'channel', 'is_enabled', 'credentials', 'settings',
        'last_sync_at', 'last_sync_status', 'last_sync_message',
    ];

    protected $casts = [
        'is_enabled'   => 'boolean',
        'settings'     => 'array',
        'last_sync_at' => 'datetime',
    ];

    public static function forChannel(string $channel): self
    {
        return static::firstOrNew(['channel' => $channel]);
    }

    public function getCredentials(): array
    {
        if (!$this->credentials) return [];
        try {
            return json_decode(Crypt::decryptString($this->credentials), true) ?? [];
        } catch (\Exception) {
            return [];
        }
    }

    public function setCredentials(array $data): void
    {
        $this->credentials = Crypt::encryptString(json_encode($data));
    }

    public function credential(string $key, mixed $default = null): mixed
    {
        return $this->getCredentials()[$key] ?? $default;
    }
}
