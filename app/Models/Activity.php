<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Activity extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'user_id', 'device_id', 'action', 'subject', 'meta', 'ip'];

    protected function casts(): array
    {
        return ['meta' => 'array'];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }

    public static function record(Workspace $ws, string $action, ?string $subject = null, array $meta = [],
        ?User $user = null, ?Device $device = null): void
    {
        static::create([
            'workspace_id' => $ws->id,
            'user_id' => $user?->id ?? auth()->id(),
            'device_id' => $device?->id,
            'action' => $action,
            'subject' => $subject,
            'meta' => $meta ?: null,
            'ip' => request()?->ip(),
        ]);
    }
}
