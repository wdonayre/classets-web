<?php

namespace App\Services;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Platform-wide settings a superadmin sets in the web app (Admin → Global storage), stored
 * encrypted in `platform_settings`. Each falls back to its `.env` value when not set here.
 */
class PlatformSettings
{
    /** setting key => config key used as the fallback */
    public const KEYS = [
        'r2.account_id' => 'classets.builtin.account_id',
        'r2.bucket' => 'classets.builtin.bucket',
        'r2.access_key_id' => 'classets.builtin.access_key_id',
        'r2.secret_access_key' => 'classets.builtin.secret_access_key',
        'builtin.limit_gb' => 'classets.builtin.limit_gb',
        'builtin.warn_percent' => 'classets.builtin.warn_percent',
    ];

    /** Read once per app instance (one request / one test), keyed so it never leaks across them. */
    private static ?array $cache = null;

    private static ?int $cacheFor = null;

    public static function get(string $key): mixed
    {
        $stored = self::all()[$key] ?? null;

        return $stored !== null && $stored !== '' ? $stored : config(self::KEYS[$key] ?? $key);
    }

    /** True when the value comes from this table, not `.env`. */
    public static function storedHere(string $key): bool
    {
        return (self::all()[$key] ?? '') !== '';
    }

    public static function set(string $key, ?string $value): void
    {
        DB::table('platform_settings')->updateOrInsert(['key' => $key],
            ['value' => $value === null || $value === '' ? null : Crypt::encryptString($value), 'updated_at' => now(), 'created_at' => now()]);
        self::$cache = null;
    }

    public static function forget(): void
    {
        self::$cache = null;
    }

    /** @return array<string, string> */
    private static function all(): array
    {
        if (self::$cache === null || self::$cacheFor !== spl_object_id(app())) {
            self::$cache = [];
            self::$cacheFor = spl_object_id(app());
            try {
                if (! Schema::hasTable('platform_settings')) {
                    return self::$cache;
                }
                foreach (DB::table('platform_settings')->whereNotNull('value')->get() as $row) {
                    try {
                        self::$cache[$row->key] = Crypt::decryptString($row->value);
                    } catch (Throwable) {
                        // written with another APP_KEY: ignore, fall back to .env
                    }
                }
            } catch (Throwable) {
                // no database yet (e.g. during install)
            }
        }

        return self::$cache;
    }
}
