<?php

namespace App\Http\Controllers;

use App\Models\Workspace;
use App\Services\Workspaces;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;

class AuthController extends Controller
{
    /** Organization whose admins require Clauth for this email's domain, if any. */
    private function clauthOrgFor(string $email): ?Workspace
    {
        $domain = strtolower(substr(strrchr($email, '@') ?: '', 1));

        return $domain === '' ? null
            : Workspace::where('require_clauth', true)->where('clauth_domain', $domain)->first();
    }

    public function showSignIn()
    {
        return Inertia::render('Auth/SignIn');
    }

    public function signIn(Request $r)
    {
        $data = $r->validate(['email' => 'required|email', 'password' => 'required|string']);
        if ($org = $this->clauthOrgFor($data['email'])) {
            throw ValidationException::withMessages([
                'email' => "{$org->name} signs in with Clauth. Passwords for this address are turned off.",
            ]);
        }
        if (! Auth::attempt(['email' => strtolower($data['email']), 'password' => $data['password']], $r->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'That email and password don\'t match an account.']);
        }
        $r->session()->regenerate();
        $r->user()->forceFill(['last_sign_in_at' => now()])->saveQuietly();

        return redirect()->intended('/files');
    }

    public function showSignUp()
    {
        return Inertia::render('Auth/SignUp');
    }

    public function signUp(Request $r, Workspaces $workspaces)
    {
        $data = $r->validate([
            'name' => 'required|string|max:80',
            'email' => 'required|email|max:190|unique:users,email',
            'password' => ['required', Password::min(10)],
            'terms' => 'accepted',
        ], ['email.unique' => 'There is already an account with this email. Sign in instead.']);
        if ($org = $this->clauthOrgFor($data['email'])) {
            throw ValidationException::withMessages([
                'email' => "{$org->name} manages accounts for this address through Clauth.",
            ]);
        }
        $user = $workspaces->register($data['name'], $data['email'], $data['password']);
        Auth::login($user, true);
        $r->session()->regenerate();

        return redirect()->intended('/files')->with('success', 'Account created. Your workspace is ready.');
    }

    public function signOut(Request $r)
    {
        Auth::logout();
        $r->session()->invalidate();
        $r->session()->regenerateToken();

        return redirect('/sign-in');
    }
}
