<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentWorkspace;
use App\Models\Activity;
use App\Models\Blob;
use App\Models\Workspace;
use App\Storage\StorageManager;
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
        $bytes = (int) Blob::where('workspace_id', $ws->id)->sum('size');
        $gb = $bytes / 1e9;

        return Inertia::render('Settings/Index', [
            'workspace' => $ws->only(['id', 'name', 'kind', 'clauth_org', 'clauth_domain', 'require_clauth']),
            'storage' => [
                'driver' => $ws->storage_driver,
                'account_id' => $cfg['account_id'] ?? '',
                'bucket' => $cfg['bucket'] ?? '',
                'access_key_id' => isset($cfg['access_key_id']) ? substr($cfg['access_key_id'], 0, 6).'…' : '',
                'has_secret' => ! empty($cfg['secret_access_key']),
            ],
            'localAllowed' => StorageManager::localAllowed(),
            'r2GuideUrl' => config('classets.r2_guide_url'),
            'usage' => [
                'bytes' => $bytes,
                'files' => Blob::where('workspace_id', $ws->id)->count(),
                'estimate_usd' => round(max(0, $gb - 10) * 0.015, 2),
            ],
            'isOwner' => $r->user()->roleIn($ws) === 'owner',
        ]);
    }

    public function workspace(Request $r)
    {
        $ws = $this->requireOwner($r);
        $data = $r->validate([
            'name' => 'required|string|max:80',
            'kind' => 'required|in:personal,organization',
            'clauth_domain' => 'nullable|string|max:120|regex:/^[a-z0-9.-]+\.[a-z]{2,}$/i',
            'require_clauth' => 'boolean',
        ]);
        $data['clauth_domain'] = $data['clauth_domain'] ? strtolower($data['clauth_domain']) : null;
        $data['require_clauth'] = (bool) ($data['require_clauth'] ?? false) && $data['clauth_domain'];
        $ws->update($data);
        Activity::record($ws, 'workspace.updated', $ws->name, ['require_clauth' => $data['require_clauth']]);

        return back()->with('success', 'Workspace saved.');
    }

    public function storage(Request $r)
    {
        $ws = $this->requireOwner($r);
        $data = $r->validate([
            'driver' => StorageManager::localAllowed() ? 'required|in:local,r2' : 'required|in:r2',
            'account_id' => 'required_if:driver,r2|nullable|string|max:64',
            'bucket' => 'required_if:driver,r2|nullable|string|max:63',
            'access_key_id' => 'nullable|string|max:128',
            'secret_access_key' => 'nullable|string|max:256',
        ]);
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

        return back()->with('success', 'Storage settings saved. Use Test connection to check them.');
    }

    public function testStorage(Request $r)
    {
        $ws = $this->requireOwner($r);
        try {
            $error = StorageManager::for($ws)->test();
        } catch (StorageNotSet $e) {
            $error = $e->getMessage();
        }
        Activity::record($ws, 'storage.tested', $ws->storage_driver, ['ok' => $error === null]);

        return back()->with($error ? 'error' : 'success', $error ?? 'Connection works: wrote, read and deleted a test file.');
    }

    public function switchWorkspace(Request $r, Workspace $workspace)
    {
        abort_unless($this->memberOf($workspace, $r->user()), 403);
        $r->user()->update(['current_workspace_id' => $workspace->id]);

        return redirect('/files');
    }
}
