<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Paths;
use App\Services\Workspaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class WebPagesTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        return app(Workspaces::class)->register('William', 'william@example.com', 'correct-horse-battery');
    }

    public function test_guest_pages_render(): void
    {
        $this->withoutVite();
        $this->get('/sign-in')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/SignIn'));
        $this->get('/sign-up')->assertOk()->assertInertia(fn (Assert $p) => $p->component('Auth/SignUp'));
        $this->get('/files')->assertRedirect('/sign-in');
    }

    public function test_every_app_page_renders_for_an_owner(): void
    {
        $this->withoutVite();
        $u = $this->owner();
        Paths::ensureFolder($u->workspace(), 'Photos/2026');

        $pages = [
            '/files' => 'Files/Index',
            '/files/Photos' => 'Files/Index',
            '/files/Photos/2026' => 'Files/Index',
            '/trash' => 'Files/Trash',
            '/devices' => 'Devices/Index',
            '/approve' => 'Devices/Approve',
            '/approve?code=ABCD-EFGH' => 'Devices/Approve',
            '/people' => 'People/Index',
            '/activity' => 'Activity/Index',
            '/settings' => 'Settings/Index',
        ];
        foreach ($pages as $url => $component) {
            $this->actingAs($u)->get($url)->assertOk()->assertInertia(fn (Assert $p) => $p->component($component));
        }
        $this->actingAs($u)->get('/files/Nope')->assertNotFound();
    }

    public function test_browser_upload_creates_a_version_and_details(): void
    {
        Storage::fake('local');
        $u = $this->owner();
        $bytes = 'quarterly numbers';
        $sha = hash('sha256', $bytes);

        $intent = $this->actingAs($u)->postJson('/web-upload/intent', [
            'path' => 'My files/q3.txt', 'sha256' => $sha, 'size' => strlen($bytes), 'mime' => 'text/plain',
        ])->assertOk()->json();
        $put = parse_url($intent['url']);
        $this->call('PUT', $put['path'].'?'.$put['query'], [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $bytes)->assertOk();
        $this->actingAs($u)->postJson('/web-upload/commit', ['upload_id' => $intent['upload_id']])->assertOk();

        $file = \App\Models\FileEntry::where('path', 'My files/q3.txt')->firstOrFail();
        $this->actingAs($u)->getJson('/file/'.$file->id)->assertOk()->assertJsonPath('versions.0.number', 1);
        $this->actingAs($u)->get('/download/'.$file->current_version_id)->assertRedirect();

        // Uploading a changed file with the same name becomes version 2 (the page retries on 409).
        $this->actingAs($u)->postJson('/web-upload/intent', [
            'path' => 'My files/q3.txt', 'sha256' => hash('sha256', 'v2'), 'size' => 2,
        ])->assertStatus(409);

        $this->actingAs($u)->post('/file/'.$file->id.'/trash')->assertRedirect();
        $this->assertNotNull($file->fresh()->trashed_at);
        $this->actingAs($u)->post('/file/'.$file->id.'/restore')->assertRedirect();
        $this->assertNull($file->fresh()->trashed_at);
    }
}
