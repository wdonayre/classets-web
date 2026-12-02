<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use App\Support\FileKind;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A file in a workspace (table `files`); its bytes live in versions → blobs. */
class FileEntry extends Model
{
    protected $table = 'files';

    protected $fillable = ['workspace_id', 'folder_id', 'name', 'path', 'current_version_id', 'trashed_at'];

    protected static function booted(): void
    {
        static::saving(function (self $m) {
            $m->path_hash = hash('sha256', (string) $m->path);
            // Search reads these straight from `files` (no joins, never storage): keep them in step
            // with the current version, whichever code path changed it.
            if ($m->isDirty('current_version_id') || $m->isDirty('name') || ($m->kind === null && $m->current_version_id)) {
                $v = $m->current_version_id ? FileVersion::with('blob')->find($m->current_version_id) : null;
                $m->size = $v?->blob?->size;
                $m->mime = $v?->mime;
                $m->kind = $v ? FileKind::of($v->mime, (string) $m->name) : null;
                $m->modified_at = $v?->modified_at;
            }
        });
    }

    protected function casts(): array
    {
        return ['trashed_at' => 'datetime', 'modified_at' => 'datetime', 'size' => 'integer'];
    }

    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class, 'file_tag', 'file_id', 'tag_id')->orderBy('name');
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
