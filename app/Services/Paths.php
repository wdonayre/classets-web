<?php

namespace App\Services;

use App\Models\Folder;
use App\Models\Workspace;
use InvalidArgumentException;

/** Cleans file paths and makes sure the folders for a path exist. */
class Paths
{
    /** Normalise a relative path: `/`-separated, no empty, `.` or `..` segments, NFC. */
    public static function clean(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        if (class_exists(\Normalizer::class)) {
            $path = \Normalizer::normalize($path, \Normalizer::FORM_C) ?: $path;
        }
        if (str_starts_with($path, '/')) {
            throw new InvalidArgumentException('Path must be relative.');
        }
        $parts = [];
        foreach (explode('/', $path) as $seg) {
            if ($seg === '' || $seg === '.') {
                continue;
            }
            if ($seg === '..' || str_contains($seg, "\0") || mb_strlen($seg) > 255) {
                throw new InvalidArgumentException('Bad path segment.');
            }
            $parts[] = $seg;
        }
        if (! $parts) {
            throw new InvalidArgumentException('Empty path.');
        }

        return implode('/', $parts);
    }

    public static function parent(string $path): ?string
    {
        $pos = strrpos($path, '/');

        return $pos === false ? null : substr($path, 0, $pos);
    }

    public static function name(string $path): string
    {
        $pos = strrpos($path, '/');

        return $pos === false ? $path : substr($path, $pos + 1);
    }

    /** Find or create the folder at `$path` and all of its ancestors. */
    public static function ensureFolder(Workspace $ws, string $path): Folder
    {
        $parent = null;
        $acc = '';
        foreach (explode('/', self::clean($path)) as $seg) {
            $acc = $acc === '' ? $seg : $acc.'/'.$seg;
            $parent = Folder::firstOrCreate(
                ['workspace_id' => $ws->id, 'path' => $acc],
                ['name' => $seg, 'parent_id' => $parent?->id],
            );
        }

        return $parent;
    }
}
