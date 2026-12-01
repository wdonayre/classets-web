<?php

namespace Tests\Feature;

use App\Models\FileEntry;
use App\Models\User;
use App\Services\Workspaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Built-in storage (here: the local stand-in under blobs/builtin/), readable object keys,
 * the size limit, and delete-for-good.
 */
class BuiltinStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $u;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->u = app(Workspaces::class)->register('William Donayre', 'william@example.com', 'correct-horse-battery');
        $this->actingAs($this->u);
    }

    private function upload(string $path, string $bytes): \Illuminate\Testing\TestResponse
    {
        $data = ['path' => $path, 'sha256' => hash('sha256', $bytes), 'size' => strlen($bytes), 'mime' => 'text/plain'];
        $intent = $this->postJson('/web-upload/intent', $data);
        if ($intent->status() === 409) {
            $intent = $this->postJson('/web-upload/intent', $data + ['base_version_id' => $intent->json('current_version_id')]);
        }
        if ($intent->status() !== 200 || $intent->json('action') === 'done') {
            return $intent;
        }
        $put = parse_url($intent->json('url'));
        $this->call('PUT', $put['path'].'?'.$put['query'], [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $bytes)->assertOk();

        return $this->postJson('/web-upload/commit', ['upload_id' => $intent->json('upload_id')])->assertOk();
    }

    private function stored(string $key): ?string
    {
        $path = 'blobs/builtin/'.$this->u->workspace()->storage_folder.'/'.$key;

        return Storage::disk('local')->exists($path) ? Storage::disk('local')->get($path) : null;
    }

    public function test_new_accounts_start_on_built_in_with_their_own_folder(): void
    {
        $ws = $this->u->workspace();
        $this->assertSame('builtin', $ws->storage_driver);
        $this->get('/settings')->assertOk()->assertInertia(fn (Assert $p) => $p
            ->where('storage.driver', 'builtin')->where('storage.ready', true)
            ->where('usage.limit', 7_000_000_000)->where('drivers', ['builtin'])->where('canSwitch', true));
        $this->assertMatchesRegularExpression('/^[a-z0-9]{6}-william-donayre$/', $ws->fresh()->storage_folder);
        $this->assertStringNotContainsString('example.com', $ws->fresh()->storage_folder);
    }

    public function test_files_are_stored_by_path_and_older_versions_move_aside(): void
    {
        $this->upload('My files/notes/plan.txt', 'version one');
        $this->assertSame('version one', $this->stored('My files/notes/plan.txt'));

        $this->upload('My files/notes/plan.txt', 'version two!');
        $file = FileEntry::where('path', 'My files/notes/plan.txt')->firstOrFail();
        $this->assertSame('version two!', $this->stored('My files/notes/plan.txt'));
        $this->assertSame('version one', $this->stored(".versions/{$file->id}/1-plan.txt"));
        $this->assertNull($this->stored('.uploads/'.\App\Models\Upload::first()->id), 'upload object is cleaned up');
        $this->assertSame(strlen('version one') + strlen('version two!'), $this->u->workspace()->fresh()->bytes_used);

        // Restoring version 1 copies it back to the path as version 3; version 2 moves aside.
        $v1 = $file->versions()->where('number', 1)->first();
        $this->post('/file/'.$file->id.'/restore', ['version_id' => $v1->id])->assertSessionHas('success');
        $this->assertSame('version one', $this->stored('My files/notes/plan.txt'));
        $this->assertSame('version two!', $this->stored(".versions/{$file->id}/2-plan.txt"));
        $this->get('/download/'.$file->fresh()->current_version_id)->assertRedirect();
    }

    public function test_same_bytes_elsewhere_are_copied_without_an_upload(): void
    {
        $this->upload('My files/a.txt', 'shared bytes');
        $this->upload('My files/copy/b.txt', 'shared bytes')->assertJsonPath('action', 'done');
        $this->assertSame('shared bytes', $this->stored('My files/copy/b.txt'));
        $this->assertSame(2 * strlen('shared bytes'), $this->u->workspace()->fresh()->bytes_used);
    }

    public function test_trash_moves_the_file_and_delete_for_good_frees_space(): void
    {
        $this->upload('My files/old.txt', 'old stuff');
        $this->upload('My files/old.txt', 'old stuff 2');
        $file = FileEntry::where('path', 'My files/old.txt')->firstOrFail();

        $this->post('/file/'.$file->id.'/trash')->assertSessionHas('success');
        $this->assertNull($this->stored('My files/old.txt'));
        $this->assertSame('old stuff 2', $this->stored(".trash/{$file->id}/old.txt"));

        $this->post('/file/'.$file->id.'/restore')->assertSessionHas('success');
        $this->assertSame('old stuff 2', $this->stored('My files/old.txt'));

        $this->post('/file/'.$file->id.'/trash');
        $this->get('/trash')->assertInertia(fn (Assert $p) => $p->has('files', 1)->where('trashBytes', strlen('old stuff 2')));
        $this->post('/trash/empty')->assertSessionHas('success');
        $this->assertNull($this->stored(".trash/{$file->id}/old.txt"));
        $this->assertNull($this->stored(".versions/{$file->id}/1-old.txt"));
        $this->assertSame(0, $this->u->workspace()->fresh()->bytes_used);
        $this->get('/trash')->assertInertia(fn (Assert $p) => $p->has('files', 0));
        $this->post('/file/'.$file->id.'/restore')->assertSessionHas('error');

        // The same path can be used again afterwards.
        $this->upload('My files/old.txt', 'brand new');
        $this->assertSame('brand new', $this->stored('My files/old.txt'));
    }

    public function test_uploads_stop_at_the_limit(): void
    {
        config(['classets.builtin.limit_gb' => 0.00000002]); // 20 bytes
        $this->upload('My files/a.txt', 'twelve bytes');

        $this->postJson('/web-upload/intent', [
            'path' => 'My files/b.txt', 'sha256' => hash('sha256', 'more than eight'), 'size' => 15,
        ])->assertStatus(403)->assertJsonPath('error', 'quota_full')->assertJsonPath('limit', 20)
            ->assertJsonPath('used', 12);

        $this->get('/files/My%20files')->assertInertia(fn (Assert $p) => $p->where('storageLimit', 20)->where('storageBytes', 12));

        // Freeing space lets uploads continue.
        $file = FileEntry::where('path', 'My files/a.txt')->firstOrFail();
        $this->post('/file/'.$file->id.'/trash');
        $this->post('/file/'.$file->id.'/purge')->assertSessionHas('success');
        $this->upload('My files/b.txt', 'more than eight');
    }

    public function test_personal_accounts_cannot_use_their_own_bucket(): void
    {
        $this->post('/settings/storage', [
            'driver' => 'r2', 'account_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'bucket' => 'personal-classets',
            'access_key_id' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0', 'secret_access_key' => '5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e',
        ])->assertSessionHasErrors('driver');
        // The kind can't be changed from Settings either (only a superadmin sets it).
        $this->post('/settings/workspace', ['name' => 'Mine', 'kind' => 'organization'])->assertSessionHasNoErrors();
        $this->assertSame('personal', $this->u->workspace()->fresh()->kind);
        $this->assertSame('builtin', $this->u->workspace()->fresh()->storage_driver);
    }

    public function test_organizations_may_use_their_own_bucket_until_they_have_files(): void
    {
        $ws = $this->u->workspace();
        $ws->forceFill(['kind' => 'organization'])->save();
        $this->upload('My files/a.txt', 'hello');
        $this->post('/settings/storage', [
            'driver' => 'r2', 'account_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'bucket' => 'org-classets',
            'access_key_id' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0', 'secret_access_key' => '5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e',
        ])->assertSessionHas('error');
        $this->assertSame('builtin', $ws->fresh()->storage_driver);

        $other = app(Workspaces::class)->register('Maria', 'maria@example.com', 'correct-horse-battery');
        $other->workspace()->forceFill(['kind' => 'organization'])->save();
        $this->actingAs($other)->post('/settings/storage', [
            'driver' => 'r2', 'account_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'bucket' => 'org-classets',
            'access_key_id' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0', 'secret_access_key' => '5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e5e',
        ])->assertSessionHas('success');
        $ows = $other->workspace()->fresh();
        $this->assertSame('r2', $ows->storage_driver);
        $this->assertNull(\App\Storage\StorageManager::limit($ows));
        $this->assertSame('Photos/beach.jpg', \App\Storage\Keys::file($ows, 'Photos/beach.jpg'));
    }

    public function test_tidy_recounts_usage(): void
    {
        $this->upload('My files/a.txt', 'hello');
        $this->u->workspace()->forceFill(['bytes_used' => 999])->save();
        $this->artisan('classets:storage-tidy')->assertSuccessful();
        $this->assertSame(5, $this->u->workspace()->fresh()->bytes_used);
    }
}
