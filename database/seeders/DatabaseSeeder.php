<?php

namespace Database\Seeders;

use App\Models\FolderAccess;
use App\Models\Membership;
use App\Models\User;
use App\Services\Paths;
use App\Services\Workspaces;
use Illuminate\Database\Seeder;
use RuntimeException;

/**
 * Local test accounts with a fixed password, so you can sign in after `migrate:fresh --seed`.
 *
 *   owner@classets.test   owner of "Test workspace" (folders: My files, Photos, Clients/Alab Apparel)
 *   member@classets.test  member of the same workspace, view only on Photos
 *
 * Password: CLASSETS_DEMO_PASSWORD from .env, or "classets-test" when unset (see README).
 * Refuses to run in production.
 */
class DatabaseSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new RuntimeException('Test accounts are never created in production.');
        }

        $password = env('CLASSETS_DEMO_PASSWORD') ?: 'classets-test';
        $accounts = app(Workspaces::class);

        $owner = User::where('email', 'owner@classets.test')->first()
            ?? $accounts->register('Test Owner', 'owner@classets.test', $password);
        $ws = $owner->workspace();
        $ws->update(['name' => 'Test workspace']);
        $photos = Paths::ensureFolder($ws, 'Photos');
        Paths::ensureFolder($ws, 'Clients/Alab Apparel');

        $member = User::where('email', 'member@classets.test')->first()
            ?? $accounts->register('Test Member', 'member@classets.test', $password);
        Membership::firstOrCreate(
            ['workspace_id' => $ws->id, 'user_id' => $member->id],
            ['role' => 'member'],
        );
        $member->update(['current_workspace_id' => $ws->id]);
        FolderAccess::updateOrCreate(
            ['folder_id' => $photos->id, 'user_id' => $member->id],
            ['level' => 'view'],
        );

        $this->command?->info('Test accounts: owner@classets.test and member@classets.test (password: see DatabaseSeeder).');
    }
}
