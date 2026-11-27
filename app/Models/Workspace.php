<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class Workspace extends Model
{
    protected $fillable = ['name', 'kind', 'owner_id', 'storage_driver', 'storage_config', 'clauth_org',
        'clauth_domain', 'require_clauth', 'settings', 'storage_folder', 'bytes_used', 'storage_limit'];

    protected $hidden = ['storage_config'];

    protected function casts(): array
    {
        return [
            'storage_config' => 'encrypted:array',
            'require_clauth' => 'boolean',
            'settings' => 'array',
            'bytes_used' => 'integer',
            'storage_limit' => 'integer',
        ];
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_id');
    }

    public function members(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'memberships')->withPivot('role', 'source')->withTimestamps();
    }

    public function folders(): HasMany
    {
        return $this->hasMany(Folder::class);
    }

    public function devices(): HasMany
    {
        return $this->hasMany(Device::class);
    }

    /**
     * This workspace's folder in the built-in bucket: "<6 random chars>-<slug>", set once and never
     * renamed (renaming would mean copying every object). Not the email: folder names show up
     * in Cloudflare logs and listings, and emails change.
     */
    public function storageFolder(): string
    {
        if (! $this->storage_folder) {
            $base = $this->kind === 'personal' ? ($this->owner?->name ?? $this->name) : $this->name;
            $slug = rtrim(substr(Str::slug($base), 0, 40), '-') ?: 'workspace';
            do {
                $folder = strtolower(Str::random(6)).'-'.$slug;
            } while (self::where('storage_folder', $folder)->exists());
            $this->forceFill(['storage_folder' => $folder])->save();
        }

        return $this->storage_folder;
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }
}
