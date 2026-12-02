<?php

namespace Tests\Feature;

use App\Storage\R2BlobStore;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** "Test connection" also asks the bucket the CORS question a browser asks before an upload. */
class StorageBrowserCheckTest extends TestCase
{
    private function store(): R2BlobStore
    {
        return new R2BlobStore([
            'account_id' => 'a1b2c3d4e5f60718293a4b5c6d7e8f90', 'bucket' => 'classets',
            'access_key_id' => '0f1e2d3c4b5a69788796a5b4c3d2e1f0', 'secret_access_key' => str_repeat('5e', 32),
        ]);
    }

    public function test_bucket_without_a_cors_rule_is_reported(): void
    {
        Http::fake(['*' => Http::response('', 403)]); // what R2 answers today: 403, no CORS headers
        $error = $this->store()->browserCheck('https://app.getclassets.com');
        $this->assertNotNull($error);
        $this->assertStringContainsString('CORS', $error);
        $this->assertStringContainsString('https://app.getclassets.com', $error);
        Http::assertSent(fn (Request $r) => $r->method() === 'OPTIONS'
            && $r->header('Origin') === ['https://app.getclassets.com']
            && $r->header('Access-Control-Request-Method') === ['PUT']);
    }

    public function test_bucket_allowing_this_site_passes_for_put_and_get(): void
    {
        Http::fake(['*' => Http::response('', 200, ['Access-Control-Allow-Origin' => 'https://app.getclassets.com'])]);
        $this->assertNull($this->store()->browserCheck('https://app.getclassets.com'));
        Http::assertSentCount(2);
    }

    public function test_rule_for_another_site_is_not_enough(): void
    {
        Http::fake(['*' => Http::response('', 200, ['Access-Control-Allow-Origin' => 'https://app.classets.thecakelabs.com'])]);
        $this->assertNotNull($this->store()->browserCheck('https://app.getclassets.com'));
    }
}
