<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentWorkspace;
use App\Models\Activity;
use App\Models\Device;
use App\Models\DeviceFolderRule;
use App\Models\Folder;
use App\Models\Pairing;
use App\Services\Access;
use App\Services\Pairings;
use Illuminate\Http\Request;
use Inertia\Inertia;

class DevicesController extends Controller
{
    use CurrentWorkspace;

    public function __construct(private Access $access, private Pairings $pairings) {}

    public function index(Request $r)
    {
        $ws = $this->ws($r);
        $user = $r->user();
        $manager = $user->canManage($ws);

        $topFolders = Folder::where('workspace_id', $ws->id)->whereNull('parent_id')->orderBy('name')->get();
        $devices = Device::with('user')->where('workspace_id', $ws->id)
            ->when(! $manager, fn ($q) => $q->where('user_id', $user->id))
            ->orderByRaw("status = 'revoked'")->orderByDesc('last_seen_at')->get()
            ->map(function (Device $d) use ($topFolders) {
                $online = $d->last_seen_at && $d->last_seen_at->gt(now()->subMinutes(2));

                return [
                    'id' => $d->id, 'name' => $d->name, 'os' => $d->os, 'kind' => $d->kind, 'status' => $d->status,
                    'online' => $online && $d->status === 'active', 'user' => $d->user->name,
                    'app_version' => $d->app_version, 'last_seen_at' => $d->last_seen_at?->toIso8601String(),
                    'last_ip' => $d->last_ip, 'fingerprint' => $d->fingerprint(), 'stats' => $d->stats,
                    'wipe_on_revoke' => $d->wipe_on_revoke, 'created_at' => $d->created_at->toIso8601String(),
                    'rules' => $d->kind === 'mobile' ? [] : $topFolders
                        ->filter(fn ($f) => $this->access->canView($d->user, $f))
                        ->map(fn ($f) => [
                            'folder_id' => $f->id, 'name' => $f->name, 'travel' => $f->effectiveTravel(),
                            'mode' => $this->access->travelsToDevices($f) ? $this->access->deviceMode($d, $f) : 'blocked',
                            'locked' => (bool) DeviceFolderRule::where('device_id', $d->id)->where('folder_id', $f->id)->value('locked'),
                        ])->values(),
                ];
            });

        $pending = $manager ? Pairing::with('user')->where('workspace_id', $ws->id)->where('status', 'requested')
            ->where('expires_at', '>', now())->latest()->get()
            ->map(fn ($p) => ['user_code' => $p->user_code, 'name' => $p->name, 'os' => $p->os, 'kind' => $p->kind,
                'requested_by' => $p->user?->name, 'created_at' => $p->created_at->toIso8601String()]) : [];

        return Inertia::render('Devices/Index', ['devices' => $devices, 'pending' => $pending, 'canManage' => $manager]);
    }

    private function editable(Request $r, Device $device): bool
    {
        $ws = $this->ws($r);

        return $device->workspace_id === $ws->id && ($r->user()->canManage($ws) || $device->user_id === $r->user()->id);
    }

    public function revoke(Request $r, Device $device)
    {
        abort_unless($this->editable($r, $device), 403);
        $device->update(['status' => 'revoked', 'wipe_on_revoke' => $r->boolean('wipe', true)]);
        Activity::record($device->workspace, 'device.revoked', $device->name, ['wipe' => $device->wipe_on_revoke]);

        return back()->with('success', "{$device->name} is revoked. It can't sync anymore.");
    }

    public function rules(Request $r, Device $device)
    {
        abort_unless($this->editable($r, $device), 403);
        $data = $r->validate(['folder_id' => 'required|integer', 'mode' => 'required|in:sync,on_demand,off', 'locked' => 'boolean']);
        $folder = Folder::where('workspace_id', $device->workspace_id)->findOrFail($data['folder_id']);
        $existing = DeviceFolderRule::where('device_id', $device->id)->where('folder_id', $folder->id)->first();
        $manager = $r->user()->canManage($device->workspace);
        if ($existing?->locked && ! $manager) {
            return back()->with('error', 'An admin locked this rule.');
        }
        DeviceFolderRule::updateOrCreate(['device_id' => $device->id, 'folder_id' => $folder->id],
            ['mode' => $data['mode'], 'locked' => $manager ? (bool) ($data['locked'] ?? $existing?->locked) : (bool) $existing?->locked]);
        Activity::record($device->workspace, 'device.rule_changed', $device->name.' · '.$folder->path, ['mode' => $data['mode']]);

        return back()->with('success', 'Sync rule saved.');
    }

    public function approvePending(Request $r, string $code)
    {
        $ws = $this->requireManager($r);
        $p = Pairing::where('workspace_id', $ws->id)->where('user_code', Pairings::normalizeCode($code))
            ->where('status', 'requested')->first();
        if (! $p || $p->isExpired()) {
            return back()->with('error', 'That request expired. Ask them to start sign-in again on the device.');
        }
        $d = $this->pairings->approve($p, $ws, $r->user(), $p->user);

        return back()->with('success', "{$d->name} is approved.");
    }

    public function denyPending(Request $r, string $code)
    {
        $ws = $this->requireManager($r);
        $p = Pairing::where('workspace_id', $ws->id)->where('user_code', Pairings::normalizeCode($code))->first();
        if ($p) {
            $this->pairings->deny($p, $r->user());
        }

        return back()->with('success', 'Request denied.');
    }
}
