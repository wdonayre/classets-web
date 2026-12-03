<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One stored object (one file version). Size is recorded here, so usage never asks Cloudflare. */
class Blob extends Model
{
    protected $fillable = ['workspace_id', 'sha256', 'size', 'stored', 'thumb_path', 'key', 'preview_path', 'preview_meta', 'preview_state'];

    protected function casts(): array
    {
        return ['size' => 'integer', 'stored' => 'boolean', 'preview_meta' => 'array'];
    }

    /** Old content-addressed key, used by blobs stored before readable keys. */
    public static function legacyKey(string $sha256): string
    {
        return 'f/'.substr($sha256, 0, 2).'/'.$sha256;
    }

    public function key(): string
    {
        return $this->key ?? self::legacyKey($this->sha256);
    }
}
