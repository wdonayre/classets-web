<?php

namespace Tests\Feature;

use App\Models\Device;
use App\Models\Pairing;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Paths;
use App\Services\Workspaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SyncApiTest extends TestCase
{
    use RefreshDatabase;

    private string $sk;

    private string $pk;

    private ?string $deviceId = null;

    private ?string $token = null;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $kp = sodium_crypto_sign_keypair();
        $this->sk = sodium_crypto_sign_secretkey($kp);
        $this->pk = sodium_crypto_sign_publickey($kp);
    }

    private function owner(): User
    {
        return app(Workspaces::class)->register('William', 'william@example.com', 'correct-horse-battery');
    }

    /** Send a request signed the way docs/api.md describes. */
    private function signed(string $method, string $uri, array $body = [])
    {
        $raw = $method === 'GET' ? '' : json_encode($body);
        $ts = (string) time();
        $msg = implode("\n", [$method, $uri, $ts, hash('sha256', $raw)]);
        $sig = base64_encode(sodium_crypto_sign_detached($msg, $this->sk));

        return $this->call($method, $uri, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$this->token,
            'HTTP_X_CLASSETS_DEVICE' => $this->deviceId,
            'HTTP_X_CLASSETS_TIMESTAMP' => $ts,
            'HTTP_X_CLASSETS_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
        ], $raw);
    }

    private function pairAs(User $approver): void
    {
        $start = $this->postJson('/api/v1/pair/start', [
            'name' => 'WILLIAM-PC', 'os' => 'windows', 'app_version' => '0.1.0', 'public_key' => base64_encode($this->pk),
        ])->assertCreated()->json();
        $this->postJson('/api/v1/pair/poll', ['pairing_id' => $start['pairing_id']])->assertStatus(202);

        $this->actingAs($approver)->get('/approve?code='.$start['user_code'])->assertOk();
        $this->actingAs($approver)->post('/approve', ['code' => $start['user_code'], 'action' => 'approve'])
            ->assertRedirect('/devices');

        $poll = $this->postJson('/api/v1/pair/poll', ['pairing_id' => $start['pairing_id']])->assertOk()->json();
        $this->assertSame('approved', $poll['status']);
        $this->deviceId = $poll['device_id'];
        $this->token = $poll['token'];
        // The token is handed out once only.
        $this->postJson('/api/v1/pair/poll', ['pairing_id' => $start['pairing_id']])->assertStatus(410);
        auth()->logout();
    }

    public function test_owner_approves_a_typed_code_from_the_phone(): void
    {
        $owner = $this->owner();
        $this->pairAs($owner); // this device stands in for the owner's phone

        $laptop = sodium_crypto_sign_keypair();
        $start = $this->postJson('/api/v1/pair/start', [
            'name' => 'TEST-LAPTOP', 'os' => 'macos', 'app_version' => '0.1.0',
            'public_key' => base64_encode(sodium_crypto_sign_publickey($laptop)),
        ])->assertCreated()->json();
        $code = strtolower(str_replace('-', '', $start['user_code']));

        $this->signed('GET', '/api/v1/pairings/'.$code)->assertOk()
            ->assertJsonPath('name', 'TEST-LAPTOP')->assertJsonPath('os', 'macos');
        $this->signed('GET', '/api/v1/pairings/ZZZZ-ZZZZ')->assertNotFound();
        $this->signed('POST', '/api/v1/pairings/'.$code.'/approve')->assertOk();

        $poll = $this->postJson('/api/v1/pair/poll', ['pairing_id' => $start['pairing_id']])->assertOk()->json();
        $this->assertSame('approved', $poll['status']);
        $device = \App\Models\Device::find($poll['device_id']);
        $this->assertSame($owner->id, $device->user_id);
        $this->assertSame($owner->workspace()->id, $device->workspace_id);
        // Already used: the code can't be looked up or approved again.
        $this->signed('GET', '/api/v1/pairings/'.$code)->assertNotFound();
    }

    public function test_full_device_round_trip(): void
    {
        $owner = $this->owner();
        $this->pairAs($owner);

        $this->signed('GET', '/api/v1/me')->assertOk()->assertJsonPath('device.name', 'WILLIAM-PC')->assertJsonPath('role', 'owner');
        $this->signed('GET', '/api/v1/folders')->assertOk()->assertJsonPath('folders.0.path', 'My files')
            ->assertJsonPath('folders.0.mode', 'sync');

        // Upload a new file: intent → PUT bytes to the one-file link → commit.
        $bytes = "hello classets\n";
        $sha = hash('sha256', $bytes);
        $intent = $this->signed('POST', '/api/v1/files/intent', [
            'path' => 'My files/notes/hello.txt', 'sha256' => $sha, 'size' => strlen($bytes),
            'modified_at' => '2026-11-27T10:00:00Z', 'base_version_id' => null,
        ])->assertOk()->json();
        $this->assertSame('upload', $intent['action']);
        $put = parse_url($intent['url']);
        $this->call('PUT', $put['path'].'?'.$put['query'], [], [], [], ['CONTENT_TYPE' => 'application/octet-stream'], $bytes)
            ->assertOk();
        $commit = $this->signed('POST', '/api/v1/files/commit', ['upload_id' => $intent['upload_id']])->assertOk()->json();
        $this->assertSame('My files/notes/hello.txt', $commit['path']);

        // Same bytes again at another path: no upload needed.
        $this->signed('POST', '/api/v1/files/intent', [
            'path' => 'My files/copy.txt', 'sha256' => $sha, 'size' => strlen($bytes), 'base_version_id' => null,
        ])->assertOk()->assertJsonPath('action', 'done');

        // Changing it from an old base is a conflict.
        $this->signed('POST', '/api/v1/files/intent', [
            'path' => 'My files/notes/hello.txt', 'sha256' => str_repeat('a', 64), 'size' => 3, 'base_version_id' => 999,
        ])->assertStatus(409)->assertJsonPath('current_version_id', $commit['version_id']);

        $changes = $this->signed('GET', '/api/v1/changes?since=0')->assertOk()->json();
        $this->assertCount(2, $changes['changes']);
        $this->assertSame($sha, $changes['changes'][0]['sha256']);

        $dl = $this->signed('GET', '/api/v1/files/versions/'.$commit['version_id'].'/download')->assertOk()->json();
        $get = parse_url($dl['url']);
        $resp = $this->get($get['path'].'?'.$get['query'])->assertOk();
        $this->assertSame($bytes, $resp->streamedContent());

        $this->signed('POST', '/api/v1/files/delete', ['path' => 'My files/copy.txt'])->assertOk();
        $after = $this->signed('GET', '/api/v1/changes?since='.$changes['cursor'])->json();
        $this->assertTrue($after['changes'][0]['deleted']);

        $this->signed('POST', '/api/v1/heartbeat', ['pending_up' => 0, 'pending_down' => 0])->assertOk();
    }

    public function test_device_makes_new_top_level_folders_but_not_loose_files(): void
    {
        $owner = $this->owner();
        $this->pairAs($owner);

        // A folder made on the computer (or a linked folder) becomes a Classets folder.
        $this->signed('POST', '/api/v1/files/intent', [
            'path' => 'Invoices/2026/a.pdf', 'sha256' => str_repeat('c', 64), 'size' => 1, 'base_version_id' => null,
        ])->assertOk()->assertJsonPath('action', 'upload');
        $paths = collect($this->signed('GET', '/api/v1/folders')->json('folders'))->pluck('path')->all();
        $this->assertSame(['Invoices', 'Invoices/2026', 'My files'], $paths);

        // A file sitting loose at the top has no folder to live in.
        $this->signed('POST', '/api/v1/files/intent', [
            'path' => 'loose.png', 'sha256' => str_repeat('d', 64), 'size' => 1, 'base_version_id' => null,
        ])->assertStatus(422)->assertJsonPath('error', 'bad_path');
    }

    public function test_bad_signature_and_revoked_device_are_refused(): void
    {
        $owner = $this->owner();
        $this->pairAs($owner);

        $good = $this->sk;
        $this->sk = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
        $this->signed('GET', '/api/v1/me')->assertStatus(401)->assertJsonPath('reason', 'bad_signature');
        $this->sk = $good;

        Device::find($this->deviceId)->update(['status' => 'revoked', 'wipe_on_revoke' => true]);
        $this->signed('GET', '/api/v1/me')->assertStatus(401)->assertJsonPath('error', 'revoked')->assertJsonPath('wipe', true);
    }

    public function test_member_rules_hidden_and_web_only_folders(): void
    {
        $owner = $this->owner();
        $ws = Workspace::first();
        Paths::ensureFolder($ws, 'Raw shoot')->update(['travel' => 'web_only']);
        Paths::ensureFolder($ws, 'Contracts')->update(['travel' => 'hidden']);
        $member = app(Workspaces::class)->register('Grace', 'grace@example.com', 'another-long-password');
        app(Workspaces::class)->invite($ws, $owner, 'grace@example.com', 'member');
        $member->update(['current_workspace_id' => $ws->id]);

        // A member's device must be approved by an owner or admin.
        $start = $this->postJson('/api/v1/pair/start', [
            'name' => 'Grace-Laptop', 'os' => 'macos', 'public_key' => base64_encode($this->pk),
        ])->json();
        $this->actingAs($member)->post('/approve', ['code' => $start['user_code'], 'action' => 'approve'])->assertRedirect('/devices');
        $this->assertSame('requested', Pairing::find($start['pairing_id'])->status);
        $this->actingAs($owner)->post('/pairings/'.$start['user_code'].'/approve')->assertRedirect();
        $poll = $this->postJson('/api/v1/pair/poll', ['pairing_id' => $start['pairing_id']])->assertOk()->json();
        $this->deviceId = $poll['device_id'];
        $this->token = $poll['token'];

        // Grace has no folder access yet: nothing to sync.
        $this->signed('GET', '/api/v1/folders')->assertOk()->assertJsonCount(0, 'folders');

        // Give her view access to everything: web-only and hidden folders still never reach the device.
        foreach ($ws->folders as $f) {
            $this->actingAs($owner)->post('/access', ['folder_id' => $f->id, 'user_id' => $member->id, 'level' => 'view']);
        }
        $paths = collect($this->signed('GET', '/api/v1/folders')->json('folders'))->pluck('path')->all();
        $this->assertSame(['My files'], $paths);

        // View access is download-only.
        $this->signed('POST', '/api/v1/files/intent', [
            'path' => 'My files/x.txt', 'sha256' => str_repeat('b', 64), 'size' => 1, 'base_version_id' => null,
        ])->assertStatus(403);
        // Only owners and admins make new top-level folders.
        $this->signed('POST', '/api/v1/files/intent', [
            'path' => 'Grace stuff/x.txt', 'sha256' => str_repeat('b', 64), 'size' => 1, 'base_version_id' => null,
        ])->assertStatus(403);
    }

    public function test_web_sign_up_and_sign_in(): void
    {
        $this->post('/sign-up', ['name' => 'Joy', 'email' => 'joy@example.com', 'password' => 'a-long-password', 'terms' => true])
            ->assertRedirect('/files');
        $this->get('/files')->assertOk();
        $this->post('/sign-out')->assertRedirect('/sign-in');
        $this->post('/sign-in', ['email' => 'joy@example.com', 'password' => 'wrong-password'])->assertSessionHasErrors('email');
        $this->post('/sign-in', ['email' => 'joy@example.com', 'password' => 'a-long-password'])->assertRedirect('/files');
    }
}
