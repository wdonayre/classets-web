<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;

/** Make an account a superadmin (or stop it being one). Server only: there is no web UI for this. */
class Superadmin extends Command
{
    protected $signature = 'classets:superadmin {email} {--remove : Take the superadmin role away}';

    protected $description = 'Give or remove the platform superadmin role';

    public function handle(): int
    {
        $user = User::where('email', strtolower($this->argument('email')))->first();
        if (! $user) {
            $this->error('No account with that email.');

            return self::FAILURE;
        }
        $user->forceFill(['is_superadmin' => ! $this->option('remove')])->save();
        $this->info($user->is_superadmin ? "{$user->email} is now a superadmin." : "{$user->email} is no longer a superadmin.");

        return self::SUCCESS;
    }
}
