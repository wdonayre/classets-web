<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Folder extends Model
{
    public const TRAVEL = ['cloud_direct', 'direct_only', 'web_only', 'hidden'];

    protected $fillable = ['workspace_id', 'parent_id', 'name', 'path', 'travel'];

    protected static function booted(): void
    {
        static::saving(fn (self $m) => $m->path_hash = hash('sha256', (string) $m->path));
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Folder::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Folder::class, 'parent_id');
    }

    public function access(): HasMany
    {
        return $this->hasMany(FolderAccess::class);
    }

    /** This folder and every ancestor, nearest first. */
    public function lineage(): array
    {
        $chain = [];
        $node = $this;
        while ($node) {
            $chain[] = $node;
            $node = $node->parent;
        }

        return $chain;
    }

    public function effectiveTravel(): string
    {
        foreach ($this->lineage() as $f) {
            if ($f->travel) {
                return $f->travel;
            }
        }

        return 'cloud_direct';
    }
}
