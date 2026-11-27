<?php

namespace App\Storage;

use App\Models\Workspace;

/**
 * Object keys, readable and mirroring the Classets folders:
 *
 *   <root>Photos/2026/beach.jpg            current version
 *   <root>.versions/<file id>/3-beach.jpg  older versions
 *   <root>.trash/<file id>/beach.jpg       deleted files (current version)
 *   <root>.uploads/<upload id>             in-flight uploads, moved into place on commit
 *
 * <root> is the workspace folder on built-in storage and empty on the workspace's own bucket.
 */
class Keys
{
    public const RESERVED = ['.versions', '.trash', '.uploads', '.files'];

    private const MAX = 1000; // R2 allows 1024 bytes per key

    public static function file(Workspace $ws, string $path): string
    {
        $top = explode('/', $path, 2)[0];
        $key = StorageManager::root($ws).(in_array($top, self::RESERVED, true) ? '.files/'.$path : $path);

        return strlen($key) <= self::MAX ? $key
            : StorageManager::root($ws).'.files/'.sha1($path).'/'.self::short(basename($path));
    }

    public static function version(Workspace $ws, int $fileId, int $number, string $name): string
    {
        return StorageManager::root($ws).".versions/{$fileId}/{$number}-".self::short($name);
    }

    public static function trash(Workspace $ws, int $fileId, string $name): string
    {
        return StorageManager::root($ws).".trash/{$fileId}/".self::short($name);
    }

    public static function upload(Workspace $ws, string $uploadId): string
    {
        return StorageManager::root($ws).".uploads/{$uploadId}";
    }

    private static function short(string $name): string
    {
        return strlen($name) <= 200 ? $name : mb_strcut($name, 0, 200);
    }
}
