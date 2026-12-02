<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;

/** A workspace tag. Names are lowercase and unique per workspace; colour is 1–6 (see tag colours in app.css). */
class Tag extends Model
{
    public const COLORS = 6;

    protected $fillable = ['workspace_id', 'name', 'color'];

    protected function casts(): array
    {
        return ['color' => 'integer'];
    }

    public function files(): BelongsToMany
    {
        return $this->belongsToMany(FileEntry::class, 'file_tag', 'tag_id', 'file_id');
    }

    /** "  Q4 Invoices " → "q4 invoices"; letters, numbers, spaces, - _ . only; null when empty. */
    public static function clean(string $name): ?string
    {
        $name = mb_strtolower(trim(preg_replace('/\s+/u', ' ', $name) ?? ''));
        $name = preg_replace('/[^\p{L}\p{N} ._-]/u', '', $name) ?? '';
        $name = mb_substr(trim($name), 0, 40);

        return $name === '' ? null : $name;
    }

    public function toCard(): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'color' => $this->color];
    }
}
