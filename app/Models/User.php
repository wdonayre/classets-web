<?php

namespace App\Models;

use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected $fillable = ['name', 'email', 'password', 'current_workspace_id'];

    protected $hidden = ['password', 'remember_token'];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'is_superadmin' => 'boolean',
            'last_sign_in_at' => 'datetime',
        ];
    }

    public function workspaces(): BelongsToMany
    {
        return $this->belongsToMany(Workspace::class, 'memberships')->withPivot('role', 'source')->withTimestamps();
    }

    public function currentWorkspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class, 'current_workspace_id');
    }

    /** The workspace the person is working in, falling back to their first one. */
    public function workspace(): ?Workspace
    {
        return $this->currentWorkspace ?? $this->workspaces()->orderBy('memberships.id')->first();
    }

    public function roleIn(Workspace $workspace): ?string
    {
        return Membership::where('workspace_id', $workspace->id)->where('user_id', $this->id)->value('role');
    }

    public function canManage(Workspace $workspace): bool
    {
        return in_array($this->roleIn($workspace), ['owner', 'admin'], true);
    }
}
