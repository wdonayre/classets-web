<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentWorkspace;
use App\Models\Tag;
use App\Models\Activity;
use App\Models\Blob;
use App\Models\FileEntry;
use App\Services\Quota;
use App\Models\Workspace;
use App\Storage\StorageManager;
use App\Storage\R2Keys;
use App\Storage\StorageNotSet;
use Illuminate\Http\Request;
use Inertia\Inertia;

class SettingsController extends Controller
{
    use CurrentWorkspace;

    public function index(Request $r)
    {
        $ws = $this->ws($r);
        $cfg = $ws->storage_config ?? [];
        $own = $ws->storage_driver === 'r2';
        $gb = $own ? $ws->bytes_used / 1e9 : 0;

        return Inertia::render('Settings/Index', [
            'workspace' => $ws->only(['id', 'name', 'kind', 'clauth_org', 'clauth_domain', 'require_clauth']),
            'storage' => [
                'driver' => $ws->storage_driver,
                'ready' => StorageManager::ready($ws),
                'account_id' => $cfg['account_id'] ?? '',
                'bucket' => $cfg['bucket'] ?? '',
                'access_key_id' => isset($cfg['access_key_id']) ? substr($cfg['access_key_id'], 0, 6).'…' : '',
                'has_secret' => ! empty($cfg['secret_access_key']),
                'folder' => $ws->storage_driver === 'builtin' ? $ws->storageFolder() : null,
                'builtin_bucket' => StorageManager::platformBucket(),
            ],
            'drivers' => StorageManager::allowedDrivers($ws),
            'builtinAvailable' => StorageManager::builtinAvailable(),
            'canSwitch' => ! Blob::where('workspace_id', $ws->id)->exists(),
            'r2GuideUrl' => config('classets.r2_guide_url'),
            'usage' => [
                ...Quota::breakdown($ws),
                'limit' => StorageManager::limit($ws),
                'builtin_limit' => StorageManager::defaultLimit(),
                'warn_percent' => StorageManager::warnPercent(),
                'files' => FileEntry::where('workspace_id', $ws->id)->whereNotNull('current_version_id')->count(),
                'estimate_usd' => round(max(0, $gb - 10) * 0.015, 2),
            ],
            'isOwner' => $r->user()->roleIn($ws) === 'owner',
            'tags' => $r->user()->canManage($ws)
                ? Tag::where('workspace_id', $ws->id)->withCount('files')->orderBy('name')->get()
                    ->map(fn (Tag $t) => $t->toCard() + ['count' => $t->files_count])->values()
                : null,
        ]);
    }

    public function workspace(Request $r)
    {
        $ws = $this->requireOwner($r);
        // The kind (personal / organization) is set by a superadmin, not here: organizations are
        // the commercial edition and are the only ones that may bring their own bucket.
        $data = $r->validate([
            'name' => 'required|string|max:80',
            'clauth_domain' => 'nullable|string|max:120|regex:/^[a-z0-9.-]+\.[a-z]{2,}$/i',
            'require_clauth' => 'boolean',
        ]);
        $data['clauth_domain'] = $data['clauth_domain'] ? strtolower($data['clauth_domain']) : null;
        $data['require_clauth'] = (bool) ($data['require_clauth'] ?? false) && $data['clauth_domain'];
        if ($ws->kind === 'personal') {
            unset($data['clauth_domain'], $data['require_clauth']);
        }
        $ws->update($data);
        Activity::record($ws, 'workspace.updated', $ws->name, ['require_clauth' => (bool) ($data['require_clauth'] ?? false)]);

        return back()->with('success', 'Workspace saved.');
    }

    public function storage(Request $r)
    {
        $ws = $this->requireOwner($r);
        $data = $r->validate([
            'driver' => 'required|in:'.implode(',', StorageManager::allowedDrivers($ws)),
            ...R2Keys::rules('required_if:driver,r2'),
            'bucket' => 'required_if:driver,r2|nullable|string|max:63',
        ], R2Keys::messages());
        if ($data['driver'] === 'r2'
            && ($dup = R2Keys::duplicate($data['account_id'] ?? null, $data['access_key_id'] ?? null, $data['secret_access_key'] ?? null))) {
            return back()->withErrors(['access_key_id' => $dup]);
        }
        if ($data['driver'] !== $ws->storage_driver && Blob::where('workspace_id', $ws->id)->exists()) {
            // Moving stored files between buckets comes in a later update (a background move job).
            return back()->with('error', 'This workspace already has files, so its storage can\'t be switched yet. Moving files between storage options is coming soon.');
        }
        $cfg = $ws->storage_config ?? [];
        if ($data['driver'] === 'r2') {
            $cfg['account_id'] = $data['account_id'];
            $cfg['bucket'] = $data['bucket'];
            if (! empty($data['access_key_id']) && ! str_ends_with($data['access_key_id'], '…')) {
                $cfg['access_key_id'] = $data['access_key_id'];
            }
            if (! empty($data['secret_access_key'])) {
                $cfg['secret_access_key'] = $data['secret_access_key'];
            }
            if (empty($cfg['access_key_id']) || empty($cfg['secret_access_key'])) {
                return back()->with('error', 'Add the access key ID and secret access key.');
            }
        }
        $ws->update(['storage_driver' => $data['driver'], 'storage_config' => $cfg]);
        Activity::record($ws, 'storage.updated', $data['driver']); // never log key values

        return back()->with('success', $data['driver'] === 'r2'
            ? 'Storage settings saved. Use Test connection to check them.' : 'Storage settings saved.');
    }

    public function testStorage(Request $r)
    {
        $ws = $this->requireOwner($r);
        try {
            $store = StorageManager::for($ws);
            $error = $store->test() ?? $store->browserCheck(StorageManager::appOrigin());
        } catch (StorageNotSet $e) {
            $error = $e->getMessage();
        }
        Activity::record($ws, 'storage.tested', $ws->storage_driver, ['ok' => $error === null]);

        return back()->with($error ? 'error' : 'success', $error ?? 'Connection works: wrote, read and deleted a test file, and browsers on this site may upload and download.');
    }

    public function switchWorkspace(Request $r, Workspace $workspace)
    {
        abort_unless($this->memberOf($workspace, $r->user()), 403);
        $r->user()->update(['current_workspace_id' => $workspace->id]);

        return redirect('/files');
    }
}
