<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FolderAccess extends Model
{
    protected $table = 'folder_access';

    protected $fillable = ['folder_id', 'user_id', 'level'];
}
