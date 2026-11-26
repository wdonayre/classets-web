<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Pairing extends Model
{
    use HasUuids;

    protected $fillable = ['user_code', 'name', 'os', 'kind', 'app_version', 'public_key', 'status', 'workspace_id',
        'user_id', 'device_id', 'token_plain', 'ip', 'expires_at'];

    protected $hidden = ['token_plain', 'public_key'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'token_plain' => 'encrypted'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function isExpired(): bool
    {
        return $this->expires_at->isPast();
    }
}
