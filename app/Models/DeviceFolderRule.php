<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DeviceFolderRule extends Model
{
    protected $fillable = ['device_id', 'folder_id', 'mode', 'locked'];

    protected function casts(): array
    {
        return ['locked' => 'boolean'];
    }
}
