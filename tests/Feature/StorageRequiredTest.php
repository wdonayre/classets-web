<?php

namespace Tests\Feature;

use App\Services\Workspaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** With CLASSETS_LOCAL_STORAGE=false nothing is kept on this server: personal accounts wait for the
 *  platform bucket, organizations may add their own R2. */
class StorageRequiredTest extends TestCase
{
    use RefreshDatabase;

    public function test_uploads_wait_for_r2_when_local_storage_is_off(): void
    {
        $this->withoutVite();
        config(['classets.local_storage' => false]);
        $u = app(Workspaces::class)->register('Owner', 'owner@example.com', 'correct-horse-battery');
        $this->actingAs($u);
        $this->get('/files/My%20files')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('storageReady', false));
        $this->post('/settings/storage', [
            'driver' => 'r2', 'account_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'bucket' => 'files',
            'access_key_id' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0', 'secret_access_key' => '5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e',
        ])->assertSessionHasErrors('driver');

        $u->workspace()->forceFill(['kind' => 'organization'])->save();
        $this->get('/files/My%20files')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('storageReady', false));
        $this->get('/settings')->assertOk()
            ->assertInertia(fn (Assert $p) => $p->where('drivers', ['builtin', 'r2'])
                ->where('r2GuideUrl', 'https://getclassets.com/guides/r2-storage'));

        $this->postJson('/web-upload/intent', [
            'path' => 'My files/a.txt', 'sha256' => hash('sha256', 'hi'), 'size' => 2,
        ])->assertStatus(403)->assertJson(['error' => 'storage_not_set']);

        // Local can't be chosen; R2 can.
        $this->post('/settings/storage', ['driver' => 'local'])->assertSessionHasErrors('driver');
        $this->post('/settings/storage', [
            'driver' => 'r2', 'account_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'bucket' => 'files',
            'access_key_id' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0', 'secret_access_key' => '5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e',
        ])->assertSessionHasNoErrors();
        $this->get('/files/My%20files')->assertInertia(fn (Assert $p) => $p->where('storageReady', true));
    }

    public function test_local_storage_still_works_when_on(): void
    {
        $this->withoutVite();
        $u = app(Workspaces::class)->register('Owner', 'owner@example.com', 'correct-horse-battery');
        $this->actingAs($u)->get('/files/My%20files')
            ->assertInertia(fn (Assert $p) => $p->where('storageReady', true));
    }
}
