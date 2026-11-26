<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Blob extends Model
{
    protected $fillable = ['workspace_id', 'sha256', 'size', 'thumb_path'];

    /** Object key in storage: content-addressed, so names and paths never show in the bucket. */
    public static function keyFor(string $sha256): string
    {
        return 'f/'.substr($sha256, 0, 2).'/'.$sha256;
    }

    public function key(): string
    {
        return self::keyFor($this->sha256);
    }
}
