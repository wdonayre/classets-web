<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentWorkspace;
use App\Models\Activity;
use App\Models\Device;
use App\Models\Folder;
use App\Models\FolderAccess;
use App\Models\Invite;
use App\Models\Membership;
use App\Models\User;
use App\Services\Workspaces;
use Illuminate\Http\Request;
use Inertia\Inertia;

class PeopleController extends Controller
{
    use CurrentWorkspace;

    public function index(Request $r)
    {
        $ws = $this->ws($r);
        $members = Membership::with('user')->where('workspace_id', $ws->id)->orderByRaw("role = 'owner' desc")
            ->orderBy('id')->get()->map(fn ($m) => [
                'id' => $m->user->id, 'name' => $m->user->name, 'email' => $m->user->email, 'role' => $m->role,
                'source' => $m->source,
                'devices' => Device::where('workspace_id', $ws->id)->where('user_id', $m->user_id)->where('status', 'active')->count(),
            ]);
        $invites = Invite::where('workspace_id', $ws->id)->whereNull('accepted_at')->get(['email', 'role', 'created_at']);
        $folders = Folder::where('workspace_id', $ws->id)->whereNull('parent_id')->orderBy('name')->get()
            ->map(fn ($f) => [
                'id' => $f->id, 'name' => $f->name, 'travel' => $f->effectiveTravel(), 'travelExplicit' => $f->travel,
                'access' => FolderAccess::where('folder_id', $f->id)->pluck('level', 'user_id'),
            ]);

        return Inertia::render('People/Index', [
            'members' => $members, 'invites' => $invites, 'folders' => $folders,
            'canManage' => $r->user()->canManage($ws), 'isOwner' => $r->user()->roleIn($ws) === 'owner',
            'workspaceKind' => $ws->kind,
        ]);
    }

    public function invite(Request $r, Workspaces $workspaces)
    {
        $ws = $this->requireManager($r);
        $data = $r->validate(['email' => 'required|email', 'role' => 'required|in:admin,member']);
        $result = $workspaces->invite($ws, $r->user(), $data['email'], $data['role']);

        return back()->with('success', $result === 'added'
            ? "{$data['email']} was added to {$ws->name}."
            : "Invite saved. {$data['email']} joins as soon as they create a Classets account with that email.");
    }

    public function role(Request $r, User $user)
    {
        $ws = $this->requireManager($r);
        $data = $r->validate(['role' => 'required|in:admin,member']);
        $m = Membership::where('workspace_id', $ws->id)->where('user_id', $user->id)->firstOrFail();
        if ($m->role === 'owner') {
            return back()->with('error', 'The owner\'s role can\'t be changed.');
        }
        $m->update(['role' => $data['role']]);
        Activity::record($ws, 'member.role_changed', $user->email, ['role' => $data['role']]);

        return back()->with('success', "{$user->name} is now {$data['role']}.");
    }

    public function remove(Request $r, User $user)
    {
        $ws = $this->requireManager($r);
        $m = Membership::where('workspace_id', $ws->id)->where('user_id', $user->id)->firstOrFail();
        if ($m->role === 'owner') {
            return back()->with('error', 'The owner can\'t be removed.');
        }
        $m->delete();
        // Removed people lose their devices at once.
        Device::where('workspace_id', $ws->id)->where('user_id', $user->id)->where('status', 'active')
            ->update(['status' => 'revoked', 'wipe_on_revoke' => true]);
        FolderAccess::whereIn('folder_id', Folder::where('workspace_id', $ws->id)->pluck('id'))->where('user_id', $user->id)->delete();
        if ($user->current_workspace_id === $ws->id) {
            $user->update(['current_workspace_id' => null]);
        }
        Activity::record($ws, 'member.removed', $user->email);

        return back()->with('success', "{$user->name} was removed and their devices were revoked.");
    }

    public function access(Request $r)
    {
        $ws = $this->requireManager($r);
        $data = $r->validate(['folder_id' => 'required|integer', 'user_id' => 'required|integer',
            'level' => 'required|in:edit,view,none,inherit']);
        $folder = Folder::where('workspace_id', $ws->id)->findOrFail($data['folder_id']);
        abort_unless(Membership::where('workspace_id', $ws->id)->where('user_id', $data['user_id'])->exists(), 404);
        if ($data['level'] === 'inherit') {
            FolderAccess::where('folder_id', $folder->id)->where('user_id', $data['user_id'])->delete();
        } else {
            FolderAccess::updateOrCreate(['folder_id' => $folder->id, 'user_id' => $data['user_id']], ['level' => $data['level']]);
        }
        Activity::record($ws, 'folder.access_changed', $folder->path, ['user' => $data['user_id'], 'level' => $data['level']]);

        return back()->with('success', 'Access saved.');
    }
}
