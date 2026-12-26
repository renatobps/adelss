<?php

namespace App\Models;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoogleDriveSetting extends Model
{
    protected $fillable = [
        'connected_account_email',
        'access_token',
        'refresh_token',
        'token_expires_at',
        'root_folder_id',
        'connected_by',
        'connected_at',
    ];

    protected $casts = [
        'access_token' => 'encrypted',
        'refresh_token' => 'encrypted',
        'token_expires_at' => 'datetime',
        'connected_at' => 'datetime',
    ];

    public function connectedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'connected_by');
    }

    public static function current(): self
    {
        return static::firstOrCreate([]);
    }

    public function isConnected(): bool
    {
        try {
            $refreshToken = $this->refresh_token;
            $accessToken = $this->access_token;
        } catch (DecryptException) {
            return false;
        }

        return filled($refreshToken) || filled($accessToken);
    }
}
