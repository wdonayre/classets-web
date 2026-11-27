<?php

namespace Tests\Feature;

use App\Services\Workspaces;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class RateLimitTest extends TestCase
{
    use RefreshDatabase;

    /** A device waiting for approval must not use up the sign-in limit of the same address. */
    public function test_pairing_poll_does_not_block_sign_in(): void
    {
        app(Workspaces::class)->register('William', 'william@example.com', 'correct-horse-battery');
        $kp = sodium_crypto_sign_keypair();
        $start = $this->postJson('/api/v1/pair/start', [
            'name' => 'WILLIAM-PC', 'os' => 'macos', 'app_version' => '0.1.0',
            'public_key' => base64_encode(sodium_crypto_sign_publickey($kp)),
        ])->assertCreated()->json();

        for ($i = 0; $i < 25; $i++) {
            $this->postJson('/api/v1/pair/poll', ['pairing_id' => $start['pairing_id']])->assertStatus(202);
        }

        $this->post('/sign-in', ['email' => 'william@example.com', 'password' => 'correct-horse-battery'])
            ->assertRedirect();
        $this->assertAuthenticated();
    }

    public function test_sign_in_is_still_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->post('/sign-in', ['email' => 'x@example.com', 'password' => 'wrong-password-here']);
        }
        $this->post('/sign-in', ['email' => 'x@example.com', 'password' => 'wrong-password-here'])->assertStatus(429);
    }
}
