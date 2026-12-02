<?php

namespace App\Http\Controllers;

use App\Models\Device;
use App\Models\User;
use App\Models\Workspace;
use App\Services\AdminLog;
use App\Services\PlatformSettings;
use App\Storage\R2BlobStore;
use App\Storage\R2Keys;
use App\Storage\StorageManager;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Throwable;

/**
 * Platform admin (superadmins only, see the `superadmin` middleware). Shows sizes, counts and
 * bandwidth; never file names or contents.
 */
class AdminController extends Controller
{
    private const DAYS = 30;

    /** Overview + every account: storage, bandwidth (last 30 days), devices. */
    public function users(Request $r)
    {
        $since = now()->subDays(self::DAYS - 1)->toDateString();
        $bw = DB::table('transfer_days')->where('day', '>=', $since)->where('user_id', '>', 0)
            ->groupBy('user_id')->selectRaw('user_id, SUM(bytes_up) up, SUM(bytes_down) down')->get()->keyBy('user_id');
        $devices = Device::query()->groupBy('user_id')
            ->selectRaw("user_id, SUM(CASE WHEN status = 'active' THEN 1 ELSE 0 END) active, COUNT(*) total, MAX(last_seen_at) seen")
            ->get()->keyBy('user_id');
        $owned = Workspace::query()->get(['id', 'owner_id', 'kind', 'storage_driver', 'bytes_used', 'storage_limit'])->groupBy('owner_id');
        $memberOf = DB::table('memberships')->groupBy('user_id')->selectRaw('user_id, COUNT(*) n')->pluck('n', 'user_id');

        $rows = User::query()->orderBy('id')->get()->map(function (User $u) use ($bw, $devices, $owned, $memberOf) {
            $ws = $owned->get($u->id, collect());
            $personal = $ws->firstWhere('kind', 'personal');
            $d = $devices->get($u->id);
            $b = $bw->get($u->id);

            return [
                'id' => $u->id, 'name' => $u->name, 'email' => $u->email, 'is_superadmin' => (bool) $u->is_superadmin,
                'kind' => $ws->contains('kind', 'organization') ? 'organization' : 'personal',
                'workspaces' => (int) ($memberOf[$u->id] ?? 0),
                'used' => (int) $ws->sum('bytes_used'),
                'used_builtin' => (int) $ws->where('storage_driver', 'builtin')->sum('bytes_used'),
                'limit' => $personal ? StorageManager::limit($personal) : null,
                'up' => (int) ($b->up ?? 0), 'down' => (int) ($b->down ?? 0),
                'devices' => (int) ($d->active ?? 0), 'devices_total' => (int) ($d->total ?? 0),
                'last_seen' => collect([$d->seen ?? null, $u->last_sign_in_at])->filter()->map(fn ($t) => \Illuminate\Support\Carbon::parse($t))->max()?->toIso8601String(),
                'joined' => $u->created_at?->toDateString(),
            ];
        });

        return Inertia::render('Admin/Users', [
            'users' => $rows,
            'totals' => $this->totals(),
            'days' => self::DAYS,
        ]);
    }

    public function user(Request $r, User $user)
    {
        $since = now()->subDays(self::DAYS - 1)->toDateString();
        $workspaces = $user->workspaces()->with('owner:id,name,email')->get()->map(fn (Workspace $w) => [
            ...$this->workspaceRow($w), 'role' => $w->pivot->role,
        ]);
        $daily = DB::table('transfer_days')->where('user_id', $user->id)->where('day', '>=', $since)
            ->groupBy('day')->selectRaw('day, SUM(bytes_up) up, SUM(bytes_down) down')->orderBy('day')->get()
            ->keyBy(fn ($row) => substr((string) $row->day, 0, 10));
        $series = [];
        for ($i = self::DAYS - 1; $i >= 0; $i--) {
            $day = now()->subDays($i)->toDateString();
            $series[] = ['day' => $day, 'up' => (int) ($daily[$day]->up ?? 0), 'down' => (int) ($daily[$day]->down ?? 0)];
        }
        $perDevice = DB::table('transfer_days')->where('user_id', $user->id)->where('day', '>=', $since)
            ->groupBy('device_id')->selectRaw('device_id, SUM(bytes_up) up, SUM(bytes_down) down')->get()->keyBy('device_id');
        $devices = Device::where('user_id', $user->id)->with('workspace:id,name')->orderByDesc('last_seen_at')->get()
            ->map(fn (Device $d) => [
                'id' => $d->id, 'name' => $d->name, 'os' => $d->os, 'kind' => $d->kind, 'app_version' => $d->app_version,
                'status' => $d->status, 'workspace' => $d->workspace?->name, 'last_seen' => $d->last_seen_at?->toIso8601String(),
                'added' => $d->created_at?->toDateString(),
                'up' => (int) ($perDevice[$d->id]->up ?? 0), 'down' => (int) ($perDevice[$d->id]->down ?? 0),
            ]);
        $web = $perDevice[''] ?? null;

        return Inertia::render('Admin/User', [
            'person' => [
                'id' => $user->id, 'name' => $user->name, 'email' => $user->email, 'is_superadmin' => (bool) $user->is_superadmin,
                'joined' => $user->created_at?->toDateString(), 'last_sign_in' => $user->last_sign_in_at?->toIso8601String(),
            ],
            'workspaces' => $workspaces,
            'devices' => $devices,
            'web' => ['up' => (int) ($web->up ?? 0), 'down' => (int) ($web->down ?? 0)],
            'series' => $series,
            'days' => self::DAYS,
            'defaultLimit' => StorageManager::defaultLimit(),
        ]);
    }

    /** Every workspace (personal + organization) with storage mode, usage and bandwidth. */
    public function organizations(Request $r)
    {
        return Inertia::render('Admin/Organizations', [
            'workspaces' => Workspace::query()->with('owner:id,name,email')->orderBy('id')->get()->map(fn ($w) => $this->workspaceRow($w)),
            'totals' => $this->totals(),
            'days' => self::DAYS,
            'defaultLimit' => StorageManager::defaultLimit(),
        ]);
    }

    /** Change a workspace's kind or its own built-in limit. */
    public function updateWorkspace(Request $r, Workspace $workspace)
    {
        $data = $r->validate([
            'kind' => 'sometimes|in:personal,organization',
            'limit_gb' => 'sometimes|nullable|numeric|min:0.1|max:100000',
        ]);
        if (isset($data['kind']) && $data['kind'] !== $workspace->kind) {
            if ($data['kind'] === 'personal' && $workspace->storage_driver !== 'builtin'
                && DB::table('blobs')->where('workspace_id', $workspace->id)->exists()) {
                return back()->with('error', 'This workspace keeps files in its own bucket, so it can\'t become personal (built-in only) until they are moved.');
            }
            $workspace->kind = $data['kind'];
            if ($data['kind'] === 'personal' && $workspace->storage_driver !== 'builtin') {
                $workspace->storage_driver = 'builtin';
            }
            AdminLog::record('workspace.kind', (string) $workspace->id, ['kind' => $data['kind']]);
        }
        if (array_key_exists('limit_gb', $data)) {
            $workspace->storage_limit = $data['limit_gb'] ? (int) round($data['limit_gb'] * 1e9) : null;
            AdminLog::record('workspace.limit', (string) $workspace->id, ['limit' => $workspace->storage_limit]);
        }
        $workspace->save();

        return back()->with('success', 'Workspace updated.');
    }

    public function storage(Request $r)
    {
        $set = fn (string $k) => PlatformSettings::storedHere($k) ? 'here' : (config(PlatformSettings::KEYS[$k]) ? 'env' : null);
        $akid = (string) PlatformSettings::get('r2.access_key_id');

        return Inertia::render('Admin/Storage', [
            'settings' => [
                'account_id' => (string) PlatformSettings::get('r2.account_id'),
                'bucket' => (string) PlatformSettings::get('r2.bucket'),
                'access_key_id' => $akid !== '' ? substr($akid, 0, 6).'…' : '',
                'has_secret' => (string) PlatformSettings::get('r2.secret_access_key') !== '',
                'limit_gb' => (float) PlatformSettings::get('builtin.limit_gb'),
                'warn_percent' => (int) PlatformSettings::get('builtin.warn_percent'),
            ],
            'source' => [
                'account_id' => $set('r2.account_id'), 'bucket' => $set('r2.bucket'),
                'access_key_id' => $set('r2.access_key_id'), 'secret_access_key' => $set('r2.secret_access_key'),
            ],
            'configured' => StorageManager::platformConfigured(),
            'tested' => PlatformSettings::storedHere('storage.test_result') ? PlatformSettings::get('storage.test_result') : null,
            'localFallback' => ! StorageManager::platformConfigured() && StorageManager::localAllowed(),
            'totals' => $this->totals(),
        ]);
    }

    public function saveStorage(Request $r)
    {
        $data = $r->validate([
            ...R2Keys::rules(),
            'bucket' => 'required|string|min:3|max:63|regex:/^[a-z0-9][a-z0-9-]*[a-z0-9]$/',
            'limit_gb' => 'required|numeric|min:0.1|max:100000',
            'warn_percent' => 'required|integer|min:1|max:99',
        ], R2Keys::messages());
        if ($dup = R2Keys::duplicate($data['account_id'] ?? null, $data['access_key_id'] ?? null, $data['secret_access_key'] ?? null)) {
            return back()->withErrors(['access_key_id' => $dup]);
        }
        $before = StorageManager::platformConfig();
        PlatformSettings::set('r2.account_id', $data['account_id'] ?? '');
        PlatformSettings::set('r2.bucket', $data['bucket']);
        if (! empty($data['access_key_id']) && ! str_ends_with($data['access_key_id'], '…')) {
            PlatformSettings::set('r2.access_key_id', $data['access_key_id']);
        }
        if (! empty($data['secret_access_key'])) {
            PlatformSettings::set('r2.secret_access_key', $data['secret_access_key']);
        }
        if (StorageManager::platformConfig() !== $before) {
            PlatformSettings::set('storage.test_result', ''); // new connection details: not tested yet
        }
        PlatformSettings::set('builtin.limit_gb', (string) $data['limit_gb']);
        PlatformSettings::set('builtin.warn_percent', (string) $data['warn_percent']);
        // never log key values
        AdminLog::record('platform.storage', $data['bucket'], [
            'limit_gb' => (float) $data['limit_gb'], 'warn_percent' => (int) $data['warn_percent'],
            'keys_changed' => ! empty($data['secret_access_key']) || (! empty($data['access_key_id']) && ! str_ends_with($data['access_key_id'], '…')),
        ]);

        return back()->with('success', 'Global storage saved. Use Test connection to check it.');
    }

    public function testStorage(Request $r)
    {
        if (! StorageManager::platformConfigured()) {
            return back()->with('error', 'Add the account ID, bucket, access key ID and secret first.');
        }
        try {
            $store = new R2BlobStore(StorageManager::platformConfig());
            $error = $store->test() ?? $store->browserCheck(StorageManager::appOrigin());
        } catch (Throwable $e) {
            report($e);
            $error = 'Could not reach the bucket. Check the account ID and keys.';
        }
        // The "Connected" badge shows only after a test that passed, not just because keys are filled in.
        PlatformSettings::set('storage.test_result', $error === null ? 'ok' : 'failed');
        AdminLog::record('platform.storage.test', null, ['ok' => $error === null]);

        return back()->with($error ? 'error' : 'success', $error ?? 'Connection works: wrote, read and deleted a test file, and browsers on this site may upload and download.');
    }

    private function workspaceRow(Workspace $w): array
    {
        $since = now()->subDays(self::DAYS - 1)->toDateString();
        $bw = DB::table('transfer_days')->where('workspace_id', $w->id)->where('day', '>=', $since)
            ->selectRaw('COALESCE(SUM(bytes_up),0) up, COALESCE(SUM(bytes_down),0) down')->first();

        return [
            'id' => $w->id, 'name' => $w->name, 'kind' => $w->kind,
            'owner' => $w->owner ? ['id' => $w->owner->id, 'name' => $w->owner->name, 'email' => $w->owner->email] : null,
            'driver' => $w->storage_driver, 'ready' => StorageManager::ready($w),
            'folder' => $w->storage_driver === 'builtin' ? $w->storage_folder : null,
            'used' => (int) $w->bytes_used, 'limit' => StorageManager::limit($w), 'own_limit' => $w->storage_limit,
            'people' => DB::table('memberships')->where('workspace_id', $w->id)->count(),
            'devices' => Device::where('workspace_id', $w->id)->where('status', 'active')->count(),
            'files' => DB::table('files')->where('workspace_id', $w->id)->whereNotNull('current_version_id')->count(),
            'up' => (int) $bw->up, 'down' => (int) $bw->down,
            'created' => $w->created_at?->toDateString(),
        ];
    }

    /** @return array<string, int|string|null> */
    private function totals(): array
    {
        $since = now()->subDays(self::DAYS - 1)->toDateString();
        $bw = DB::table('transfer_days')->where('day', '>=', $since)
            ->selectRaw('COALESCE(SUM(bytes_up),0) up, COALESCE(SUM(bytes_down),0) down')->first();

        return [
            'users' => User::count(),
            'workspaces' => Workspace::count(),
            'organizations' => Workspace::where('kind', 'organization')->count(),
            'devices' => Device::where('status', 'active')->count(),
            'builtin_used' => (int) Workspace::where('storage_driver', 'builtin')->sum('bytes_used'),
            'own_used' => (int) Workspace::where('storage_driver', 'r2')->sum('bytes_used'),
            'up' => (int) $bw->up, 'down' => (int) $bw->down,
            'bucket' => StorageManager::platformBucket(),
        ];
    }
}
