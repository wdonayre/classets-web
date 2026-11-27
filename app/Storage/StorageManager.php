<?php

namespace App\Storage;

use App\Models\Workspace;

class StorageManager
{
    /** @throws StorageNotSet when the workspace has no R2 bucket and local storage is off */
    public static function for(Workspace $ws): BlobStore
    {
        $cfg = $ws->storage_config ?? [];
        if ($ws->storage_driver === 'r2' && ! empty($cfg['bucket'])) {
            return new R2BlobStore($cfg);
        }
        if (! self::localAllowed()) {
            throw new StorageNotSet;
        }

        return new LocalBlobStore('ws'.$ws->id);
    }

    public static function localAllowed(): bool
    {
        return (bool) config('classets.local_storage', true);
    }
}
