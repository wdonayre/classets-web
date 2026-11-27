<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A file in a workspace (table `files`); its bytes live in versions → blobs. */
class FileEntry extends Model
{
    protected $table = 'files';

    protected $fillable = ['workspace_id', 'folder_id', 'name', 'path', 'current_version_id', 'trashed_at'];

    protected static function booted(): void
    {
        static::saving(fn (self $m) => $m->path_hash = hash('sha256', (string) $m->path));
    }

    protected function casts(): array
    {
        return ['trashed_at' => 'datetime'];
    }

    public function folder(): BelongsTo
    {
        return $this->belongsTo(Folder::class);
    }

    public function versions(): HasMany
    {
        return $this->hasMany(FileVersion::class, 'file_id')->orderByDesc('number');
    }

    public function current(): BelongsTo
    {
        return $this->belongsTo(FileVersion::class, 'current_version_id');
    }
}
