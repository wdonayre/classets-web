<?php

namespace App\Services;

use App\Models\Device;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Bandwidth from Classets' own records: an upload counts when it is committed, a download when
 * its link is handed out (the bytes go straight between the device and the bucket, so this is
 * what was requested, not a byte count from Cloudflare).
 */
class Transfers
{
    public static function up(Workspace $ws, ?User $user, ?Device $device, int $bytes): void
    {
        self::add($ws, $user, $device, ['bytes_up' => $bytes, 'uploads' => 1]);
    }

    public static function down(Workspace $ws, ?User $user, ?Device $device, int $bytes): void
    {
        self::add($ws, $user, $device, ['bytes_down' => $bytes, 'downloads' => 1]);
    }

    private static function add(Workspace $ws, ?User $user, ?Device $device, array $inc): void
    {
        $key = ['day' => now()->toDateString(), 'workspace_id' => $ws->id, 'user_id' => $user?->id ?? 0, 'device_id' => $device?->id ?? ''];
        try {
            DB::table('transfer_days')->insertOrIgnore($key);
            DB::table('transfer_days')->where($key)->incrementEach($inc);
        } catch (Throwable $e) {
            report($e); // never fail a transfer because of the counter
        }
    }
}
