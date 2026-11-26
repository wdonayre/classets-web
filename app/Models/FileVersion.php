<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FileVersion extends Model
{
    protected $fillable = ['file_id', 'blob_id', 'number', 'mime', 'modified_at', 'user_id', 'device_id'];

    protected function casts(): array
    {
        return ['modified_at' => 'datetime'];
    }

    public function file(): BelongsTo
    {
        return $this->belongsTo(FileEntry::class, 'file_id');
    }

    public function blob(): BelongsTo
    {
        return $this->belongsTo(Blob::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function device(): BelongsTo
    {
        return $this->belongsTo(Device::class);
    }
}
