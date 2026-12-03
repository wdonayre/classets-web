<?php

namespace App\Services;

use App\Models\Blob;
use App\Models\FileEntry;
use App\Models\Upload;
use App\Models\Workspace;
use App\Storage\StorageManager;
use Illuminate\Support\Facades\DB;

/**
 * Storage used by a workspace, from Classets' own records (blobs.size, checked at commit), never
 * from Cloudflare. Counts current files, older versions and trash. Thumbnails don't count.
 */
class Quota
{
    /** @throws QuotaFull when adding `$bytes` would pass the built-in limit */
    public static function check(Workspace $ws, int $bytes): void
    {
        $limit = StorageManager::limit($ws);
        if ($limit === null) {
            return;
        }
        $used = (int) $ws->fresh()->bytes_used + self::reserved($ws);
        if ($used + $bytes > $limit) {
            throw new QuotaFull($used, $limit);
        }
    }

    /** Bytes of uploads that were started but not committed yet (their links are still valid). */
    public static function reserved(Workspace $ws): int
    {
        return (int) Upload::where('workspace_id', $ws->id)->whereNull('completed_at')
            ->where('expires_at', '>', now())->sum('size');
    }

    public static function add(Workspace $ws, int $bytes): void
    {
        if ($bytes > 0) {
            Workspace::whereKey($ws->id)->increment('bytes_used', $bytes);
        } elseif ($bytes < 0) {
            Workspace::whereKey($ws->id)->update(['bytes_used' => DB::raw('CASE WHEN bytes_used > '.(-$bytes).' THEN bytes_used - '.(-$bytes).' ELSE 0 END')]);
        }
        $ws->bytes_used = (int) Workspace::whereKey($ws->id)->value('bytes_used');
    }

    /** Recount from the blobs table (fixes drift). Returns the new total. */
    public static function recount(Workspace $ws): int
    {
        $total = (int) Blob::where('workspace_id', $ws->id)->where('stored', true)->sum('size');
        $ws->forceFill(['bytes_used' => $total])->save();

        return $total;
    }

    /** @return array{current:int, versions:int, trash:int, total:int} */
    public static function breakdown(Workspace $ws): array
    {
        $current = (int) FileEntry::query()->where('files.workspace_id', $ws->id)->whereNull('files.trashed_at')
            ->join('file_versions', 'file_versions.id', '=', 'files.current_version_id')
            ->join('blobs', 'blobs.id', '=', 'file_versions.blob_id')->where('blobs.stored', true)->sum('blobs.size');
        $trash = (int) FileEntry::query()->where('files.workspace_id', $ws->id)->whereNotNull('files.trashed_at')
            ->join('file_versions', 'file_versions.id', '=', 'files.current_version_id')
            ->join('blobs', 'blobs.id', '=', 'file_versions.blob_id')->where('blobs.stored', true)->sum('blobs.size');
        $total = (int) Blob::where('workspace_id', $ws->id)->where('stored', true)->sum('size');

        return ['current' => $current, 'versions' => max(0, $total - $current - $trash), 'trash' => $trash, 'total' => $total];
    }

    /** "310 MB", "1.2 GB": same rounding as the web app's bytes() helper. */
    public static function human(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $v = (float) $bytes;
        while ($v >= 1000 && $i < count($units) - 1) {
            $v /= 1000;
            $i++;
        }

        return ($v >= 10 || $i === 0 ? (string) round($v) : rtrim(rtrim(number_format($v, 1), '0'), '.')).' '.$units[$i];
    }
}
