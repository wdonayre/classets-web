<?php

namespace App\Storage;

use App\Models\Workspace;

class StorageManager
{
    public static function for(Workspace $ws): BlobStore
    {
        $cfg = $ws->storage_config ?? [];
        if ($ws->storage_driver === 'r2' && ! empty($cfg['bucket'])) {
            return new R2BlobStore($cfg);
        }

        return new LocalBlobStore('ws'.$ws->id);
    }
}
