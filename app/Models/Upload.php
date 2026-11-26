<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class Upload extends Model
{
    use HasUuids;

    protected $fillable = ['workspace_id', 'user_id', 'device_id', 'path', 'sha256', 'size', 'mime', 'modified_at',
        'expires_at', 'completed_at'];

    protected function casts(): array
    {
        return ['modified_at' => 'datetime', 'expires_at' => 'datetime', 'completed_at' => 'datetime'];
    }
}
