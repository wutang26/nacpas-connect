<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WifiSessionCredential extends Model
{
    protected $fillable = [
        'site_id',
        'network_integration_id',
        'wifi_session_id',
        'username',
        'password',
        'status',
        'handoff_token_hash',
        'browser_session_hash',
        'handoff_expires_at',
        'provisioned_at',
        'consumed_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'password' => 'encrypted',
            'handoff_expires_at' => 'datetime',
            'provisioned_at' => 'datetime',
            'consumed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function wifiSession(): BelongsTo
    {
        return $this->belongsTo(WifiSession::class);
    }

    public function integration(): BelongsTo
    {
        return $this->belongsTo(
            NetworkIntegration::class,
            'network_integration_id'
        );
    }
}
