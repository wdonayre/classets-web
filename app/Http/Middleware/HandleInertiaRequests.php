<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Inertia\Middleware;

class HandleInertiaRequests extends Middleware
{
    protected $rootView = 'app';

    public function version(Request $request): ?string
    {
        return parent::version($request);
    }

    /** @return array<string, mixed> */
    public function share(Request $request): array
    {
        $user = $request->user();
        $ws = $user?->workspace();

        return [
            ...parent::share($request),
            'auth' => $user ? [
                'user' => $user->only(['id', 'name', 'email']) + ['is_superadmin' => (bool) $user->is_superadmin],
                'role' => $ws ? $user->roleIn($ws) : null,
                'workspace' => $ws?->only(['id', 'name', 'kind']),
                'workspaces' => $user->workspaces()->get(['workspaces.id', 'workspaces.name'])
                    ->map(fn ($w) => ['id' => $w->id, 'name' => $w->name, 'role' => $w->pivot->role]),
            ] : null,
            'flash' => [
                'success' => fn () => $request->session()->get('success'),
                'error' => fn () => $request->session()->get('error'),
            ],
            'clauthEnabled' => (bool) config('services.clauth.client_id'),
        ];
    }
}
