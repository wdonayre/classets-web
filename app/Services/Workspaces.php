<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Invite;
use App\Models\Membership;
use App\Models\User;
use App\Models\Workspace;
use App\Storage\StorageManager;
use Illuminate\Support\Facades\DB;

class Workspaces
{
    /** A new Classets account: a personal workspace with one starter folder, plus any pending invites. */
    public function register(string $name, string $email, string $password): User
    {
        return DB::transaction(function () use ($name, $email, $password) {
            $user = User::create(['name' => $name, 'email' => strtolower($email), 'password' => $password]);
            $ws = Workspace::create(['name' => $name."'s files", 'kind' => 'personal', 'owner_id' => $user->id,
                'storage_driver' => StorageManager::defaultDriver()]);
            Membership::create(['workspace_id' => $ws->id, 'user_id' => $user->id, 'role' => 'owner']);
            Paths::ensureFolder($ws, 'My files');
            $user->update(['current_workspace_id' => $ws->id]);
            Activity::record($ws, 'account.created', $user->email, [], $user);
            $this->acceptInvites($user);

            return $user;
        });
    }

    public function acceptInvites(User $user): void
    {
        foreach (Invite::where('email', strtolower($user->email))->whereNull('accepted_at')->get() as $invite) {
            Membership::firstOrCreate(
                ['workspace_id' => $invite->workspace_id, 'user_id' => $user->id],
                ['role' => $invite->role],
            );
            $invite->update(['accepted_at' => now()]);
            Activity::record(Workspace::find($invite->workspace_id), 'member.joined', $user->email, [], $user);
        }
    }

    /** Add someone to a workspace now if they have an account, otherwise when they sign up. */
    public function invite(Workspace $ws, User $by, string $email, string $role): string
    {
        $email = strtolower(trim($email));
        $user = User::where('email', $email)->first();
        if ($user) {
            Membership::firstOrCreate(['workspace_id' => $ws->id, 'user_id' => $user->id], ['role' => $role]);
            Activity::record($ws, 'member.added', $email, ['role' => $role], $by);

            return 'added';
        }
        Invite::updateOrCreate(['workspace_id' => $ws->id, 'email' => $email], ['role' => $role, 'invited_by' => $by->id]);
        Activity::record($ws, 'member.invited', $email, ['role' => $role], $by);

        return 'invited';
    }
}
