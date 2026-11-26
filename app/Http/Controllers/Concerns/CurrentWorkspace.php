<?php

namespace App\Http\Controllers\Concerns;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;

trait CurrentWorkspace
{
    protected function ws(Request $r): Workspace
    {
        $ws = $r->user()->workspace();
        abort_unless($ws, 403, 'You are not in a workspace yet.');

        return $ws;
    }

    protected function requireManager(Request $r): Workspace
    {
        $ws = $this->ws($r);
        abort_unless($r->user()->canManage($ws), 403, 'Only an owner or admin can do that.');

        return $ws;
    }

    protected function requireOwner(Request $r): Workspace
    {
        $ws = $this->ws($r);
        abort_unless($r->user()->roleIn($ws) === 'owner', 403, 'Only the owner can do that.');

        return $ws;
    }

    protected function memberOf(Workspace $ws, User $user): bool
    {
        return $user->roleIn($ws) !== null;
    }
}
