<?php

namespace App\Storage;

use App\Models\Workspace;

/**
 * Picks where a workspace's file bytes live:
 *   builtin  the platform bucket (config classets.builtin), under the workspace's own folder, size-limited
 *   r2       the workspace's own R2 bucket, at the bucket root, no Classets limit
 *   local    this server's disk (development only)
 */
class StorageManager
{
    public const DRIVERS = ['builtin', 'r2', 'local'];

    /** @throws StorageNotSet when the chosen storage isn't usable */
    public static function for(Workspace $ws): BlobStore
    {
        switch ($ws->storage_driver) {
            case 'builtin':
                if (self::platformConfigured()) {
                    return new R2BlobStore(self::platformConfig());
                }
                if (self::localAllowed()) {
                    return new LocalBlobStore('builtin');
                }
                throw new StorageNotSet('Built-in storage is not available yet. Connect your own R2 bucket in Settings.');
            case 'r2':
                $cfg = $ws->storage_config ?? [];
                if (! empty($cfg['bucket'])) {
                    return new R2BlobStore($cfg);
                }
                break;
            default:
                if (self::localAllowed()) {
                    return new LocalBlobStore('ws'.$ws->id);
                }
        }
        throw new StorageNotSet;
    }

    public static function ready(Workspace $ws): bool
    {
        try {
            self::for($ws);

            return true;
        } catch (StorageNotSet) {
            return false;
        }
    }

    /** Folder inside the bucket that holds this workspace's files ("" = bucket root). */
    public static function root(Workspace $ws): string
    {
        return $ws->storage_driver === 'builtin' ? $ws->storageFolder().'/' : '';
    }

    /** Size limit in bytes, or null when Classets sets none (own bucket, local). */
    public static function limit(Workspace $ws): ?int
    {
        if ($ws->storage_driver !== 'builtin') {
            return null;
        }

        return $ws->storage_limit ?: (int) round(config('classets.builtin.limit_gb') * 1e9);
    }

    public static function localAllowed(): bool
    {
        return (bool) config('classets.local_storage', true);
    }

    public static function platformConfigured(): bool
    {
        $c = config('classets.builtin');

        return ! empty($c['account_id']) && ! empty($c['bucket']) && ! empty($c['access_key_id']) && ! empty($c['secret_access_key']);
    }

    public static function builtinAvailable(): bool
    {
        return self::platformConfigured() || self::localAllowed();
    }

    public static function defaultDriver(): string
    {
        return config('classets.builtin.default_for_new') ? 'builtin' : 'local';
    }

    /** @return array{account_id:string, bucket:string, access_key_id:string, secret_access_key:string} */
    private static function platformConfig(): array
    {
        $c = config('classets.builtin');

        return [
            'account_id' => $c['account_id'], 'bucket' => $c['bucket'],
            'access_key_id' => $c['access_key_id'], 'secret_access_key' => $c['secret_access_key'],
        ];
    }
}
