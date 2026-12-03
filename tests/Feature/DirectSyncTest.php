<?php

namespace Tests\Feature;

use App\Models\Activity;
use App\Models\Blob;
use App\Models\User;
use App\Services\DirectKey;
use App\Services\Paths;
use App\Services\Quota;
use App\Services\Workspaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DirectSyncTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array{sk:string, pk:string, id:string, token:string}> */
    private array $devices = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function pair(User $owner, string $name, string $kind = 'desktop'): void
    {
        $kp = sodium_crypto_sign_keypair();
        $pk = sodium_crypto_sign_publickey($kp);
        $start = $this->postJson('/api/v1/pair/start', [
            'name' => $name, 'os' => $kind === 'mobile' ? 'ios' : 'macos', 'kind' => $kind,
            'app_version' => '0.2.0', 'public_key' => base64_encode($pk),
        ])->assertCreated()->json();
        $this->actingAs($owner)->post('/approve', ['code' => $start['user_code'], 'action' => 'approve']);
        auth()->logout();
        $poll = $this->postJson('/api/v1/pair/poll', ['pairing_id' => $start['pairing_id']])->assertOk()->json();
        $this->devices[$name] = ['sk' => sodium_crypto_sign_secretkey($kp), 'pk' => base64_encode($pk),
            'id' => $poll['device_id'], 'token' => $poll['token']];
    }

    private function as(string $name, string $method, string $uri, array $body = [])
    {
        $d = $this->devices[$name];
        $raw = $method === 'GET' ? '' : json_encode($body);
        $ts = (string) time();
        $sig = base64_encode(sodium_crypto_sign_detached(implode("\n", [$method, $uri, $ts, hash('sha256', $raw)]), $d['sk']));

        return $this->call($method, $uri, [], [], [], [
            'HTTP_AUTHORIZATION' => 'Bearer '.$d['token'], 'HTTP_X_CLASSETS_DEVICE' => $d['id'],
            'HTTP_X_CLASSETS_TIMESTAMP' => $ts, 'HTTP_X_CLASSETS_SIGNATURE' => $sig,
            'CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json',
        ], $raw);
    }

    public function test_direct_only_file_is_recorded_without_a_cloud_copy_and_handed_out_by_ticket(): void
    {
        $owner = app(Workspaces::class)->register('William', 'william@example.com', 'correct-horse-battery');
        $ws = $owner->workspace();
        Paths::ensureFolder($ws, 'Raw')->update(['travel' => 'direct_only']);
        $this->pair($owner, 'STUDIO-PC');
        $this->pair($owner, 'LAPTOP');
        $this->pair($owner, 'PHONE', 'mobile');

        // The studio PC adds a file: recorded, nothing to upload, no storage used.
        $sha = hash('sha256', 'raw bytes');
        $intent = $this->as('STUDIO-PC', 'POST', '/api/v1/files/intent', [
            'path' => 'Raw/shoot.cr3', 'sha256' => $sha, 'size' => 9, 'base_version_id' => null,
        ])->assertOk()->assertJsonPath('action', 'done')->assertJsonPath('stored', false)->json();
        $versionId = $intent['version_id'];
        $this->assertFalse(Blob::first()->stored);
        $this->assertSame(0, Quota::recount($ws->fresh()));

        // Same bytes from an old base: still a conflict rule like the cloud path.
        $this->as('STUDIO-PC', 'POST', '/api/v1/files/intent', [
            'path' => 'Raw/shoot.cr3', 'sha256' => str_repeat('b', 64), 'size' => 3, 'base_version_id' => null,
        ])->assertStatus(409)->assertJsonPath('current_version_id', $versionId);

        // The laptop sees the change, marked as not stored, and can't get a cloud link.
        $change = $this->as('LAPTOP', 'GET', '/api/v1/changes?since=0')->assertOk()->json('changes.0');
        $this->assertSame($sha, $change['sha256']);
        $this->assertFalse($change['stored']);
        $this->as('LAPTOP', 'GET', "/api/v1/files/versions/{$versionId}/download")->assertStatus(409)
            ->assertJsonPath('error', 'not_stored');

        // Phones never upload into a direct-only folder.
        $this->as('PHONE', 'POST', '/api/v1/files/intent', [
            'path' => 'Raw/phone.jpg', 'sha256' => $sha, 'size' => 9, 'base_version_id' => null,
        ])->assertStatus(403)->assertJsonPath('error', 'direct_only');

        // Hello: the studio PC is listening.
        $hello = $this->as('STUDIO-PC', 'POST', '/api/v1/direct/hello', ['port' => 47811, 'addresses' => ['192.168.1.20']])
            ->assertOk()->json();
        $this->assertSame(DirectKey::publicB64(), $hello['server_key']);
        $this->as('PHONE', 'POST', '/api/v1/direct/hello', ['port' => 1])->assertForbidden();
        $this->as('LAPTOP', 'POST', '/api/v1/direct/hello', ['port' => 0])->assertStatus(422);

        // The laptop asks for a ticket: signed by the server, lists the studio PC only.
        $t = $this->as('LAPTOP', 'POST', '/api/v1/direct/ticket', ['version_id' => $versionId])->assertOk()->json();
        $msg = base64_decode($t['ticket']);
        $this->assertTrue(sodium_crypto_sign_verify_detached(base64_decode($t['sig']), $msg, base64_decode($t['server_key'])));
        $ticket = json_decode($msg, true);
        $this->assertSame($this->devices['LAPTOP']['id'], $ticket['from']);
        $this->assertSame($this->devices['LAPTOP']['pk'], $ticket['from_key']);
        $this->assertSame($sha, $ticket['sha256']);
        $this->assertSame([$this->devices['STUDIO-PC']['id']], $ticket['serve']);
        $this->assertGreaterThan(time(), $ticket['exp']);
        $this->assertCount(1, $t['peers']);
        $this->assertSame($this->devices['STUDIO-PC']['pk'], $t['peers'][0]['public_key']);
        $this->assertSame(47811, $t['peers'][0]['port']);
        $this->assertContains('192.168.1.20', $t['peers'][0]['addresses']);

        // A device whose folder rule is "don't sync" gets no ticket, and isn't offered as a peer.
        $this->as('PHONE', 'POST', '/api/v1/direct/ticket', ['version_id' => $versionId])->assertForbidden();

        // Done: logged as a direct move.
        $this->as('LAPTOP', 'POST', '/api/v1/direct/done', [
            'version_id' => $versionId, 'from_device_id' => $this->devices['STUDIO-PC']['id'], 'bytes' => 9,
        ])->assertOk();
        $this->assertSame(1, Activity::where('action', 'file.moved_directly')->count());

        // On the web, the file can't be downloaded: it lives on devices only.
        $this->actingAs($owner)->from('/files/Raw')->get("/download/{$versionId}")
            ->assertRedirect('/files/Raw')->assertSessionHas('error');
    }

    public function test_cloud_direct_files_still_go_to_the_cloud_and_peers_need_a_fresh_hello(): void
    {
        $owner = app(Workspaces::class)->register('William', 'william@example.com', 'correct-horse-battery');
        $this->pair($owner, 'A');
        $this->pair($owner, 'B');
        $sha = hash('sha256', 'x');
        $this->as('A', 'POST', '/api/v1/files/intent', [
            'path' => 'My files/x.txt', 'sha256' => $sha, 'size' => 1, 'base_version_id' => null,
        ])->assertOk()->assertJsonPath('action', 'upload');

        $blob = Blob::create(['workspace_id' => $owner->workspace()->id, 'sha256' => $sha, 'size' => 1, 'key' => 'k']);
        $v = app(\App\Services\FileService::class)->createVersion($owner->workspace(), $owner, null, 'My files/x.txt',
            Paths::ensureFolder($owner->workspace(), 'My files'), $blob, null, null);

        $this->as('A', 'POST', '/api/v1/direct/hello', ['port' => 5000, 'addresses' => ['10.0.0.2']])->assertOk();
        \App\Models\Device::find($this->devices['A']['id'])->forceFill(['direct' => ['port' => 5000,
            'addresses' => ['10.0.0.2'], 'at' => time() - 600]])->saveQuietly();
        $t = $this->as('B', 'POST', '/api/v1/direct/ticket', ['version_id' => $v->id])->assertOk()->json();
        $this->assertSame([], $t['peers']); // stale hello: A is probably not running
    }
}
