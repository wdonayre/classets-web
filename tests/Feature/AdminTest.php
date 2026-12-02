<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\PlatformSettings;
use App\Services\Workspaces;
use App\Storage\StorageManager;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class AdminTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $maria;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->admin = app(Workspaces::class)->register('Admin', 'admin@example.com', 'correct-horse-battery');
        $this->maria = app(Workspaces::class)->register('Maria', 'maria@example.com', 'correct-horse-battery');
        $this->artisan('classets:superadmin', ['email' => 'admin@example.com'])->assertSuccessful();
        $this->admin->refresh();
    }

    public function test_only_superadmins_see_admin_pages(): void
    {
        foreach (['/admin/users', '/admin/organizations', '/admin/storage', '/admin/users/'.$this->admin->id] as $url) {
            $this->actingAs($this->maria)->get($url)->assertNotFound();
            $this->actingAs($this->admin)->get($url)->assertOk();
        }
        $this->actingAs($this->maria)->post('/admin/storage', ['bucket' => 'x'])->assertNotFound();
        $this->actingAs($this->admin)->get('/files')->assertInertia(fn (Assert $p) => $p->where('auth.user.is_superadmin', true));
        $this->actingAs($this->maria)->get('/files')->assertInertia(fn (Assert $p) => $p->where('auth.user.is_superadmin', false));
    }

    public function test_users_overview_shows_storage_bandwidth_and_devices(): void
    {
        $this->actingAs($this->maria);
        $bytes = 'hello world';
        $intent = $this->postJson('/web-upload/intent', ['path' => 'My files/a.txt', 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes)]);
        $put = parse_url($intent->json('url'));
        $this->call('PUT', $put['path'].'?'.$put['query'], [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $bytes)->assertOk();
        $version = $this->postJson('/web-upload/commit', ['upload_id' => $intent->json('upload_id')])->assertOk()->json('version_id');
        $this->get('/download/'.$version)->assertRedirect();

        $this->actingAs($this->admin)->get('/admin/users')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->component('Admin/Users')
            ->where('totals.users', 2)
            ->where('users.1.email', 'maria@example.com')
            ->where('users.1.used', 11)
            ->where('users.1.up', 11)
            ->where('users.1.down', 11)
            ->where('users.1.limit', 7_000_000_000)
            ->where('users.1.devices', 0));
        $this->get('/admin/users/'.$this->maria->id)->assertInertia(fn (Assert $p) => $p
            ->component('Admin/User')->has('series', 30)->where('series.29.up', 11)->where('web.down', 11)
            ->where('workspaces.0.files', 1));
    }

    public function test_global_storage_is_saved_encrypted_and_never_sent_back(): void
    {
        $this->actingAs($this->admin)->post('/admin/storage', [
            'account_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'bucket' => 'classets', 'access_key_id' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0',
            'secret_access_key' => '5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e', 'limit_gb' => 7, 'warn_percent' => 80,
        ])->assertSessionHasNoErrors()->assertSessionHas('success');
        $this->assertTrue(StorageManager::platformConfigured());
        $raw = DB::table('platform_settings')->where('key', 'r2.secret_access_key')->value('value');
        $this->assertStringNotContainsString('5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e', $raw);

        $page = $this->get('/admin/storage')->assertOk();
        $this->assertStringNotContainsString('5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e', $page->getContent());
        $this->assertStringNotContainsString('0f1e2d3c4b5a69788796a5b4c3d2e1f0', $page->getContent());
        // Filled-in keys alone don't earn the "Connected" badge: only a passing test does.
        $page->assertInertia(fn (Assert $p) => $p->where('settings.has_secret', true)->where('configured', true)->where('tested', null));
        $this->assertStringNotContainsString('5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e', (string) DB::table('admin_log')->pluck('meta')->implode(' '));

        // Saving again without retyping keeps the keys; a new limit applies to everyone without their own.
        $this->post('/admin/storage', ['account_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'bucket' => 'classets', 'access_key_id' => '0f1e2d…',
            'secret_access_key' => '', 'limit_gb' => 10, 'warn_percent' => 90])->assertSessionHasNoErrors();
        PlatformSettings::forget();
        $this->assertSame('0f1e2d3c4b5a69788796a5b4c3d2e1f0', PlatformSettings::get('r2.access_key_id'));
        $this->assertSame(10_000_000_000, StorageManager::limit($this->maria->workspace()));
    }

    public function test_global_storage_refuses_keys_with_the_wrong_shape(): void
    {
        $acc = 'a1b2c3d4e5f60718293a4b5c6d7e8f90';
        $base = ['bucket' => 'classets', 'limit_gb' => 7, 'warn_percent' => 80];
        $this->actingAs($this->admin);

        // The real mistake seen in production: one 32-character value pasted into all three fields.
        $this->post('/admin/storage', $base + ['account_id' => $acc, 'access_key_id' => $acc, 'secret_access_key' => $acc])
            ->assertSessionHasErrors(['secret_access_key']);
        $this->post('/admin/storage', $base + ['account_id' => $acc, 'access_key_id' => $acc, 'secret_access_key' => str_repeat('5e', 32)])
            ->assertSessionHasErrors(['access_key_id']);
        $this->post('/admin/storage', $base + ['account_id' => $acc, 'access_key_id' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0',
            'secret_access_key' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0'.str_repeat('a', 32)])
            ->assertSessionHasErrors(['access_key_id']);
        $this->post('/admin/storage', $base + ['account_id' => 'abc123', 'access_key_id' => 'AKID', 'secret_access_key' => ''])
            ->assertSessionHasErrors(['account_id', 'access_key_id']);
        $this->assertFalse(StorageManager::platformConfigured());
    }

    public function test_superadmin_sets_kind_and_a_per_workspace_limit(): void
    {
        $ws = $this->maria->workspace();
        $this->actingAs($this->admin)->post('/admin/workspaces/'.$ws->id, ['kind' => 'organization'])->assertSessionHas('success');
        $this->assertSame('organization', $ws->fresh()->kind);
        $this->assertContains('r2', StorageManager::allowedDrivers($ws->fresh()));

        $this->post('/admin/workspaces/'.$ws->id, ['limit_gb' => 20])->assertSessionHas('success');
        $this->assertSame(20_000_000_000, StorageManager::limit($ws->fresh()));
        $this->post('/admin/workspaces/'.$ws->id, ['limit_gb' => null]);
        $this->assertSame(7_000_000_000, StorageManager::limit($ws->fresh()));
        $this->assertSame(3, DB::table('admin_log')->count());
    }

    public function test_superadmin_command_can_remove_the_role(): void
    {
        $this->artisan('classets:superadmin', ['email' => 'admin@example.com', '--remove' => true])->assertSuccessful();
        $this->assertFalse($this->admin->fresh()->is_superadmin);
        $this->artisan('classets:superadmin', ['email' => 'nobody@example.com'])->assertFailed();
    }
}
