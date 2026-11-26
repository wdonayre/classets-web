<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentWorkspace;
use App\Models\Folder;
use App\Models\Pairing;
use App\Services\Access;
use App\Services\Pairings;
use Illuminate\Http\Request;
use Inertia\Inertia;

/** The page a device's verification link opens: check the code, then approve, deny or ask an admin. */
class ApproveController extends Controller
{
    use CurrentWorkspace;

    public function __construct(private Pairings $pairings, private Access $access) {}

    private function find(?string $code): ?Pairing
    {
        if (! $code) {
            return null;
        }
        $p = Pairing::where('user_code', Pairings::normalizeCode($code))->first();

        return $p && ! $p->isExpired() && in_array($p->status, ['pending', 'requested'], true) ? $p : null;
    }

    public function show(Request $r)
    {
        $ws = $this->ws($r);
        $user = $r->user();
        $code = (string) $r->query('code', '');
        $p = $this->find($code);

        $folders = Folder::where('workspace_id', $ws->id)->whereNull('parent_id')->orderBy('name')->get()
            ->filter(fn ($f) => $this->access->travelsToDevices($f) && $this->access->canView($user, $f))
            ->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'path' => $f->path])->values();

        return Inertia::render('Devices/Approve', [
            'code' => $code,
            'pairing' => $p ? [
                'user_code' => $p->user_code, 'name' => $p->name, 'os' => $p->os, 'kind' => $p->kind,
                'app_version' => $p->app_version, 'status' => $p->status,
                'requested_at' => $p->created_at->toIso8601String(), 'expires_at' => $p->expires_at->toIso8601String(),
                'ip' => $p->ip,
            ] : null,
            'invalid' => $code !== '' && ! $p,
            'canApprove' => $user->canManage($ws),
            'folders' => $folders,
        ]);
    }

    public function decide(Request $r)
    {
        $ws = $this->ws($r);
        $user = $r->user();
        $data = $r->validate([
            'code' => 'required|string', 'action' => 'required|in:approve,deny,request',
            'folder_ids' => 'array', 'folder_ids.*' => 'integer',
        ]);
        $p = $this->find($data['code']);
        if (! $p) {
            return back()->with('error', 'That code has expired or was already used. Start sign-in again on the device.');
        }

        if ($data['action'] === 'deny') {
            $this->pairings->deny($p, $user);

            return redirect('/devices')->with('success', "{$p->name} was denied.");
        }
        if ($data['action'] === 'request' || ! $user->canManage($ws)) {
            $this->pairings->request($p, $ws, $user);

            return redirect('/devices')->with('success', "{$p->name} is waiting for an owner or admin to approve it.");
        }
        $owner = $p->status === 'requested' && $p->user ? $p->user : $user;
        $device = $this->pairings->approve($p, $ws, $user, $owner, $data['folder_ids'] ?? []);

        return redirect('/devices')->with('success', "{$device->name} is approved. It starts syncing in a few seconds.");
    }
}
