<?php

use App\Models\Blob;
use App\Models\FileVersion;
use App\Models\Upload;
use App\Models\Workspace;
use App\Services\Quota;
use App\Services\Thumbnailer;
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

/*
 * Previews for stored files that don't have one yet: files from before previews existed, and any
 * whose after-upload run was cut short. `--retry` also retries ones that failed before.
 */
Artisan::command('classets:previews {--limit=200} {--retry}', function () {
    $q = Blob::query()->whereNull('preview_state');
    if ($this->option('retry')) {
        $q->orWhere('preview_state', 'failed');
    }
    $made = ['done' => 0, 'none' => 0, 'failed' => 0];
    foreach ($q->orderBy('id')->limit((int) $this->option('limit'))->get() as $blob) {
        $version = FileVersion::with('file')->where('blob_id', $blob->id)->latest('id')->first();
        $ws = Workspace::find($blob->workspace_id);
        if (! $version?->file || ! $ws) {
            $blob->update(['preview_state' => 'none']);

            continue;
        }
        if ($this->option('retry')) {
            $blob->update(['preview_state' => null]);
        }
        try {
            app(Thumbnailer::class)->make($ws, $blob, $version->mime, $version->file->name);
        } catch (Throwable $e) {
            report($e); // e.g. storage not reachable: leave it for the next run
        }
        $state = $blob->fresh()->preview_state ?? 'failed';
        $made[$state] = ($made[$state] ?? 0) + 1;
    }
    $this->info("Previews: {$made['done']} made, {$made['none']} nothing to make, {$made['failed']} failed.");
})->purpose('Make previews for stored files that have none yet');

Schedule::command('classets:previews')->everyTenMinutes()->withoutOverlapping();
