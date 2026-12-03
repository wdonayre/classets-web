<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Device extends Model
{
    use HasUuids;

    protected $fillable = ['workspace_id', 'user_id', 'name', 'os', 'kind', 'app_version', 'public_key', 'token_hash',
        'status', 'wipe_on_revoke', 'approved_by', 'last_seen_at', 'last_ip', 'stats', 'direct'];

    protected $hidden = ['token_hash', 'public_key'];

    protected function casts(): array
    {
        return [
            'wipe_on_revoke' => 'boolean',
            'last_seen_at' => 'datetime',
            'stats' => 'array',
            'direct' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function rules(): HasMany
    {
        return $this->hasMany(DeviceFolderRule::class);
    }

    /** Short fingerprint of the device's public key, shown on the Devices page. */
    public function fingerprint(): string
    {
        $raw = base64_decode($this->public_key, true) ?: '';

        return strtoupper(implode(':', str_split(substr(bin2hex(hash('sha256', $raw, true)), 0, 8), 2)));
    }
}
