<?php

namespace App\Storage;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * Stand-in for R2 during local development. Behaves like it: bytes go straight to an
 * expiring, signed, one-object URL (served by LocalBlobController), never through a
 * normal app route.
 */
class LocalBlobStore implements BlobStore
{
    public function __construct(private string $prefix) {}

    private function disk()
    {
        return Storage::disk('local');
    }

    private function path(string $key): string
    {
        return 'blobs/'.$this->prefix.'/'.$key;
    }

    public function uploadLink(string $key, int $size, string $mime, int $ttl, ?string $sha256 = null): array
    {
        $url = URL::temporarySignedRoute('blob.put', now()->addSeconds($ttl), array_filter([
            'p' => $this->prefix, 'k' => $key, 's' => $size, 'h' => $sha256,
        ], fn ($v) => $v !== null));

        return ['url' => $url, 'method' => 'PUT', 'headers' => ['Content-Type' => 'application/octet-stream']];
    }

    public function downloadLink(string $key, string $filename, int $ttl): string
    {
        return URL::temporarySignedRoute('blob.get', now()->addSeconds($ttl), [
            'p' => $this->prefix, 'k' => $key, 'n' => $filename,
        ]);
    }

    public function viewLink(string $key, string $filename, string $contentType, int $ttl): string
    {
        return URL::temporarySignedRoute('blob.get', now()->addSeconds($ttl), [
            'p' => $this->prefix, 'k' => $key, 'n' => $filename, 'i' => 1, 't' => $contentType,
        ]);
    }

    public function fetchUrl(string $key, int $ttl): ?string
    {
        return null; // files are on this disk: callers read them directly
    }

    public function size(string $key): ?int
    {
        return $this->disk()->exists($this->path($key)) ? $this->disk()->size($this->path($key)) : null;
    }

    public function sha256(string $key): ?string
    {
        return $this->disk()->exists($this->path($key))
            ? hash_file('sha256', $this->disk()->path($this->path($key)))
            : null;
    }

    public function read(string $key)
    {
        return $this->disk()->exists($this->path($key)) ? $this->disk()->readStream($this->path($key)) : null;
    }

    public function delete(string $key): void
    {
        $this->disk()->delete($this->path($key));
    }

    public function copy(string $from, string $to): void
    {
        $src = $this->disk()->path($this->path($from));
        $dst = $this->disk()->path($this->path($to));
        @mkdir(dirname($dst), 0775, true);
        if (! @copy($src, $dst)) {
            throw new \RuntimeException("Could not copy {$from}.");
        }
    }

    public function test(): ?string
    {
        $key = 'healthcheck/'.bin2hex(random_bytes(6));
        $this->disk()->put($this->path($key), 'ok');
        $ok = $this->disk()->get($this->path($key)) === 'ok';
        $this->delete($key);

        return $ok ? null : 'Could not write to local storage.';
    }

    /** Local links are served by this app itself, so no cross-site rule is involved. */
    public function browserCheck(string $origin): ?string
    {
        return null;
    }

    /** Absolute path used by the signed blob routes. */
    public static function absolute(string $prefix, string $key): string
    {
        return Storage::disk('local')->path('blobs/'.$prefix.'/'.$key);
    }
}
