<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class Change extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['workspace_id', 'file_id', 'path', 'deleted', 'version_id'];

    protected function casts(): array
    {
        return ['deleted' => 'boolean'];
    }
}
