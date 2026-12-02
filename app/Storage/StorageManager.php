<?php

namespace App\Storage;

use App\Models\Workspace;
use App\Services\PlatformSettings;

/**
 * Picks where a workspace's file bytes live:
 *   builtin  the platform bucket (config classets.builtin), under the workspace's own folder, size-limited
 *   r2       the workspace's own R2 bucket, at the bucket root, no Classets limit (organizations only)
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
                throw new StorageNotSet($ws->kind === 'personal'
                    ? 'Storage isn\'t switched on yet. Please try again a little later.'
                    : 'Built-in storage is not available yet. Connect your own R2 bucket in Settings.');
            case 'r2':
                $cfg = $ws->storage_config ?? [];
                if ($ws->kind !== 'personal' && ! empty($cfg['bucket'])) {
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

        return $ws->storage_limit ?: self::defaultLimit();
    }

    /** The built-in limit every workspace gets unless a superadmin set its own. */
    public static function defaultLimit(): int
    {
        return (int) round((float) PlatformSettings::get('builtin.limit_gb') * 1e9);
    }

    public static function warnPercent(): int
    {
        return (int) PlatformSettings::get('builtin.warn_percent');
    }

    /**
     * Where this workspace may keep its files. Personal workspaces: built-in only (free, limited).
     * Organizations: built-in or their own R2 bucket.
     *
     * @return list<string>
     */
    public static function allowedDrivers(Workspace $ws): array
    {
        if ($ws->kind === 'personal') {
            return ['builtin'];
        }

        return array_values(array_filter(['builtin', 'r2', self::localAllowed() ? 'local' : null]));
    }

    public static function localAllowed(): bool
    {
        return (bool) config('classets.local_storage', true);
    }

    public static function platformConfigured(): bool
    {
        $c = self::platformConfig();

        return ! empty($c['account_id']) && ! empty($c['bucket']) && ! empty($c['access_key_id']) && ! empty($c['secret_access_key']);
    }

    public static function builtinAvailable(): bool
    {
        return self::platformConfigured() || self::localAllowed();
    }

    /** New sign-ups get a personal workspace, which always uses built-in storage. */
    public static function defaultDriver(): string
    {
        return 'builtin';
    }

    /** The platform bucket: settings saved by a superadmin, else `.env`. Never sent to browsers. */
    public static function platformConfig(): array
    {
        return [
            'account_id' => PlatformSettings::get('r2.account_id'), 'bucket' => PlatformSettings::get('r2.bucket'),
            'access_key_id' => PlatformSettings::get('r2.access_key_id'), 'secret_access_key' => PlatformSettings::get('r2.secret_access_key'),
        ];
    }

    /** The web app's own origin (scheme://host[:port]), which the bucket's CORS rule must allow. */
    public static function appOrigin(): string
    {
        $u = parse_url((string) config('app.url'));

        return ($u['scheme'] ?? 'https').'://'.($u['host'] ?? 'localhost').(isset($u['port']) ? ':'.$u['port'] : '');
    }

    public static function platformBucket(): ?string
    {
        return self::platformConfigured() ? self::platformConfig()['bucket'] : null;
    }
}
