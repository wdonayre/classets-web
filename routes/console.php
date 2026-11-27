<?php

use App\Models\Upload;
use App\Models\Workspace;
use App\Services\Quota;
use App\Storage\Keys;
use App\Storage\StorageManager;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

/*
 * Nightly storage tidy: recount each workspace's usage from its records (fixes drift) and
 * delete in-flight upload objects that were never committed (older than a day).
 */
Artisan::command('classets:storage-tidy', function () {
    $fixed = 0;
    foreach (Workspace::query()->cursor() as $ws) {
        $before = (int) $ws->bytes_used;
        if (Quota::recount($ws) !== $before) {
            $fixed++;
        }
    }
    $cleaned = 0;
    Upload::whereNull('completed_at')->where('expires_at', '<', now()->subDay())->chunkById(200, function ($uploads) use (&$cleaned) {
        foreach ($uploads as $u) {
            $ws = Workspace::find($u->workspace_id);
            try {
                if ($ws) {
                    StorageManager::for($ws)->delete(Keys::upload($ws, $u->id));
                }
            } catch (Throwable $e) {
                report($e);
            }
            $u->delete();
            $cleaned++;
        }
    });
    $this->info("Usage recounted ({$fixed} corrected). Abandoned uploads removed: {$cleaned}.");
})->purpose('Recount storage usage and remove abandoned uploads');

Schedule::command('classets:storage-tidy')->dailyAt('03:15');
