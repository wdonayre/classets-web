<?php

namespace App\Storage;

use Aws\Exception\AwsException;
use Aws\S3\MultipartCopy;
use Aws\S3\S3Client;
use Throwable;

/**
 * Cloudflare R2 through its S3 API. Keys stay on this server; devices and browsers get
 * presigned, single-object URLs only. The bucket needs a CORS rule allowing PUT/GET from
 * the web app's origin for browser uploads.
 */
class R2BlobStore implements BlobStore
{
    private S3Client $s3;

    public function __construct(private array $cfg)
    {
        $this->s3 = new S3Client([
            'version' => 'latest',
            'region' => 'auto',
            'endpoint' => 'https://'.$cfg['account_id'].'.r2.cloudflarestorage.com',
            'use_path_style_endpoint' => true,
            'credentials' => ['key' => $cfg['access_key_id'], 'secret' => $cfg['secret_access_key']],
        ]);
    }

    private function bucket(): string
    {
        return $this->cfg['bucket'];
    }

    public function uploadLink(string $key, int $size, string $mime, int $ttl, ?string $sha256 = null): array
    {
        $cmd = $this->s3->getCommand('PutObject', [
            'Bucket' => $this->bucket(), 'Key' => $key, 'ContentType' => 'application/octet-stream',
        ]);
        $req = $this->s3->createPresignedRequest($cmd, "+{$ttl} seconds");

        return ['url' => (string) $req->getUri(), 'method' => 'PUT', 'headers' => ['Content-Type' => 'application/octet-stream']];
    }

    public function downloadLink(string $key, string $filename, int $ttl): string
    {
        $cmd = $this->s3->getCommand('GetObject', [
            'Bucket' => $this->bucket(), 'Key' => $key,
            'ResponseContentDisposition' => 'attachment; filename="'.addcslashes($filename, '"\\').'"',
        ]);

        return (string) $this->s3->createPresignedRequest($cmd, "+{$ttl} seconds")->getUri();
    }

    public function size(string $key): ?int
    {
        try {
            return (int) $this->s3->headObject(['Bucket' => $this->bucket(), 'Key' => $key])['ContentLength'];
        } catch (AwsException $e) {
            return null;
        }
    }

    public function sha256(string $key): ?string
    {
        return null; // Would need a full download; size is checked instead.
    }

    public function read(string $key)
    {
        try {
            $obj = $this->s3->getObject(['Bucket' => $this->bucket(), 'Key' => $key]);

            return $obj['Body']->detach();
        } catch (AwsException $e) {
            return null;
        }
    }

    public function delete(string $key): void
    {
        $this->s3->deleteObject(['Bucket' => $this->bucket(), 'Key' => $key]);
    }

    public function copy(string $from, string $to): void
    {
        $size = $this->size($from);
        if ($size === null) {
            throw new \RuntimeException("Object {$from} is missing.");
        }
        $source = $this->bucket().'/'.implode('/', array_map('rawurlencode', explode('/', $from)));
        if ($size < 5_000_000_000) { // CopyObject handles up to 5 GB
            $this->s3->copyObject(['Bucket' => $this->bucket(), 'Key' => $to, 'CopySource' => $source]);

            return;
        }
        (new MultipartCopy($this->s3, '/'.$source, [
            'bucket' => $this->bucket(), 'key' => $to, 'source_metadata' => $this->s3->headObject(['Bucket' => $this->bucket(), 'Key' => $from]),
            'part_size' => 512 * 1024 * 1024,
        ]))->copy();
    }

    public function test(): ?string
    {
        try {
            $key = 'healthcheck/'.bin2hex(random_bytes(6));
            $this->s3->putObject(['Bucket' => $this->bucket(), 'Key' => $key, 'Body' => 'ok']);
            $body = (string) $this->s3->getObject(['Bucket' => $this->bucket(), 'Key' => $key])['Body'];
            $this->s3->deleteObject(['Bucket' => $this->bucket(), 'Key' => $key]);

            return $body === 'ok' ? null : 'Read back the wrong content.';
        } catch (Throwable $e) {
            return 'R2 said: '.($e instanceof AwsException ? ($e->getAwsErrorMessage() ?: $e->getMessage()) : $e->getMessage());
        }
    }
}
