<?php

namespace App\Storage;

/** Where file bytes live. Devices and browsers only ever get one-file, expiring links. */
interface BlobStore
{
    /** @return array{url:string, method:string, headers:array<string,string>} */
    public function uploadLink(string $key, int $size, string $mime, int $ttl, ?string $sha256 = null): array;

    public function downloadLink(string $key, string $filename, int $ttl): string;

    /** Size in bytes, or null when the object does not exist. */
    public function size(string $key): ?int;

    /** SHA-256 hex of the stored object, or null when the driver cannot compute it cheaply. */
    public function sha256(string $key): ?string;

    /** Read the object (for thumbnails). Returns a stream resource or null. */
    public function read(string $key);

    public function delete(string $key): void;

    /** Server-side copy inside the same bucket (no download through this server). */
    public function copy(string $from, string $to): void;

    /** Quick round trip (write, read, delete) to check credentials. Returns an error message or null. */
    public function test(): ?string;

    /**
     * Can a browser on $origin (e.g. https://app.getclassets.com) upload and download with the
     * one-file links? Asks the storage the same permission question a browser asks first (CORS
     * preflight), without creating anything. Returns an error message or null.
     */
    public function browserCheck(string $origin): ?string;
}
