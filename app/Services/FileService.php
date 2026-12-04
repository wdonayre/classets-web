<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\Blob;
use App\Models\Change;
use App\Models\Device;
use App\Models\FileEntry;
use App\Models\FileVersion;
use App\Models\Folder;
use App\Models\Upload;
use App\Models\User;
use App\Models\Workspace;
use App\Storage\BlobStore;
use App\Storage\Keys;
use App\Storage\StorageManager;
use App\Support\FileKind;
use Aws\Exception\AwsException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use Throwable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Upload, version, delete and restore files. Shared by the web pages and the sync API. */
class FileService
{
    public const LINK_TTL = 600;

    public function __construct(private Access $access) {}

    /**
     * The folder a new file at `$path` would land in, and whether the person may write there.
     * Files must sit inside a folder (never at the workspace root).
     */
    public function targetFolder(Workspace $ws, User $user, string $path): Folder
    {
        $dir = Paths::parent($path);
        if ($dir === null) {
            throw new InvalidArgumentException('Files must be inside a folder.');
        }
        // Nearest existing ancestor decides access; missing subfolders are created.
        $probe = $dir;
        $existing = null;
        while ($probe !== null) {
            $existing = Folder::where('workspace_id', $ws->id)->where('path', $probe)->first();
            if ($existing) {
                break;
            }
            $probe = Paths::parent($probe);
        }
        if (! $existing) {
            // A new top-level folder (from a device or a linked folder): owners and admins may
            // make one, like "New folder" on the web.
            if (! $user->canManage($ws)) {
                throw new AccessDenied;
            }
            $folder = Paths::ensureFolder($ws, $dir);
            Activity::record($ws, 'folder.created', $dir, [], $user);

            return $folder;
        }
        if (! $this->access->canEdit($user, $existing)) {
            throw new AccessDenied;
        }

        return $existing->path === $dir ? $existing : Paths::ensureFolder($ws, $dir);
    }

    /**
     * @return array{action:string, version_id?:int, upload_id?:string, url?:string, method?:string,
     *               headers?:array, expires_in?:int}
     *
     * @throws Conflict|AccessDenied|InvalidArgumentException|QuotaFull
     */
    public function intent(Workspace $ws, User $user, ?Device $device, string $path, string $sha256, int $size,
        ?string $modifiedAt, ?int $baseVersionId, ?string $mime = null): array
    {
        $path = Paths::clean($path);
        if (! preg_match('/^[0-9a-f]{64}$/', $sha256) || $size < 0) {
            throw new InvalidArgumentException('Bad hash or size.');
        }
        $folder = $this->targetFolder($ws, $user, $path);

        $file = FileEntry::where('workspace_id', $ws->id)->where('path', $path)->whereNull('trashed_at')->first();
        if ($file && $file->current_version_id !== $baseVersionId) {
            $current = $file->current;
            if ($current && $current->blob->sha256 === $sha256) {
                return ['action' => 'done', 'version_id' => $current->id]; // same bytes already there
            }
            throw new Conflict($file->current_version_id);
        }

        // Same bytes already stored elsewhere in this workspace: copy them inside the bucket, no upload.
        $same = Blob::where('workspace_id', $ws->id)->where('sha256', $sha256)->where('size', $size)->where('stored', true)->first();
        if ($same) {
            Quota::check($ws, $size);
            try {
                $version = $this->place($ws, $path, fn (BlobStore $store, string $key) => $store->copy($same->key(), $key),
                    fn (Blob $blob) => $this->createVersion($ws, $user, $device, $path, $folder, $blob, $mime, $modifiedAt),
                    $sha256, $size);

                return ['action' => 'done', 'version_id' => $version->id];
            } catch (RuntimeException|AwsException $e) {
                report($e); // the old object is gone or unreadable: fall back to a normal upload
            }
        }

        Quota::check($ws, $size);
        $store = StorageManager::for($ws);
        $upload = Upload::create([
            'workspace_id' => $ws->id, 'user_id' => $user->id, 'device_id' => $device?->id,
            'path' => $path, 'sha256' => $sha256, 'size' => $size, 'mime' => $mime,
            'modified_at' => $modifiedAt ? Carbon::parse($modifiedAt) : null,
            'expires_at' => now()->addSeconds(self::LINK_TTL),
        ]);
        $link = $store->uploadLink(Keys::upload($ws, $upload->id), $size, $mime ?? 'application/octet-stream', self::LINK_TTL, $sha256);

        return ['action' => 'upload', 'upload_id' => $upload->id, ...$link, 'expires_in' => self::LINK_TTL];
    }

    /**
     * A file in a "Direct only" folder: record the version (hash + size) without any stored copy.
     * The bytes stay on the device and travel to other devices directly. Same conflict rule as
     * intent(); costs no storage.
     *
     * @throws Conflict|AccessDenied|InvalidArgumentException
     */
    public function recordDirect(Workspace $ws, User $user, Device $device, string $path, string $sha256, int $size,
        ?string $modifiedAt, ?int $baseVersionId): FileVersion
    {
        $path = Paths::clean($path);
        if (! preg_match('/^[0-9a-f]{64}$/', $sha256) || $size < 0) {
            throw new InvalidArgumentException('Bad hash or size.');
        }
        $folder = $this->targetFolder($ws, $user, $path);
        $lock = Cache::lock('classets:path:'.$ws->id.':'.sha1($path), 120);

        return $lock->block(60, function () use ($ws, $user, $device, $path, $folder, $sha256, $size, $modifiedAt, $baseVersionId) {
            $file = FileEntry::where('workspace_id', $ws->id)->where('path', $path)->whereNull('trashed_at')->first();
            if ($file && $file->current_version_id !== $baseVersionId) {
                $current = $file->current;
                if ($current && $current->blob->sha256 === $sha256) {
                    return $current;
                }
                throw new Conflict($file->current_version_id);
            }

            return DB::transaction(function () use ($ws, $user, $device, $path, $folder, $sha256, $size, $modifiedAt) {
                // No key, no preview: the server never sees these bytes.
                $blob = Blob::create(['workspace_id' => $ws->id, 'sha256' => $sha256, 'size' => $size,
                    'stored' => false, 'preview_state' => 'none']);

                return $this->createVersion($ws, $user, $device, $path, $folder, $blob, null, $modifiedAt);
            });
        });
    }

    /** @throws InvalidArgumentException when the upload is unknown, expired or the bytes don't match */
    public function commit(Workspace $ws, User $user, ?Device $device, string $uploadId): FileVersion
    {
        $upload = Upload::where('id', $uploadId)->where('workspace_id', $ws->id)->where('user_id', $user->id)->first();
        if (! $upload || $upload->completed_at) {
            throw new InvalidArgumentException('Unknown upload.');
        }
        $store = StorageManager::for($ws);
        $tmp = Keys::upload($ws, $upload->id);
        $size = $store->size($tmp);
        $hash = $size === null ? null : $store->sha256($tmp);
        if ($size !== (int) $upload->size || ($hash !== null && $hash !== $upload->sha256)) {
            throw new Mismatch;
        }
        $folder = $this->targetFolder($ws, $user, $upload->path);

        return $this->place($ws, $upload->path,
            function (BlobStore $store, string $key) use ($tmp) {
                $store->copy($tmp, $key);
                $store->delete($tmp);
            },
            function (Blob $blob) use ($ws, $user, $device, $upload, $folder) {
                $version = $this->createVersion($ws, $user, $device, $upload->path, $folder, $blob, $upload->mime,
                    $upload->modified_at?->toIso8601String());
                $upload->update(['completed_at' => now()]);
                Transfers::up($ws, $user, $device, (int) $upload->size);

                return $version;
            },
            $upload->sha256, (int) $upload->size);
    }

    /**
     * Put new bytes at a file's readable key and record them: whatever sits at that key now (the
     * previous version, or a trashed file at the same path) moves to its own key first. One path
     * at a time per workspace, so two uploads of the same file can't overwrite each other.
     *
     * @param  callable(BlobStore, string): void  $write  stores the bytes at the given key
     * @param  callable(Blob): FileVersion  $record
     */
    private function place(Workspace $ws, string $path, callable $write, callable $record, string $sha256, int $size): FileVersion
    {
        $lock = Cache::lock('classets:path:'.$ws->id.':'.sha1($path), 120);

        return $lock->block(60, function () use ($ws, $path, $write, $record, $sha256, $size) {
            $store = StorageManager::for($ws);
            $key = Keys::file($ws, $path);
            $this->vacate($ws, $store, $key);
            $write($store, $key);

            return DB::transaction(function () use ($ws, $record, $sha256, $size, $key) {
                $blob = Blob::create(['workspace_id' => $ws->id, 'sha256' => $sha256, 'size' => $size, 'key' => $key]);
                Quota::add($ws, $size);

                return $record($blob);
            });
        });
    }

    /** Move the object stored at `$key` (if any) to where its version belongs. */
    private function vacate(Workspace $ws, BlobStore $store, string $key): void
    {
        $blob = Blob::where('workspace_id', $ws->id)->where('key', $key)->first();
        if (! $blob) {
            return;
        }
        $v = FileVersion::with('file')->where('blob_id', $blob->id)->orderByDesc('id')->first();
        $to = match (true) {
            $v === null => StorageManager::root($ws).'.files/unlinked-'.$blob->id,
            $v->file->trashed_at !== null && $v->file->current_version_id === $v->id => Keys::trash($ws, $v->file_id, $v->file->name),
            default => Keys::version($ws, $v->file_id, $v->number, $v->file->name),
        };
        $this->relocate($store, $blob, $to);
    }

    private function relocate(BlobStore $store, Blob $blob, string $to): void
    {
        $from = $blob->key();
        if ($from === $to) {
            return;
        }
        $store->copy($from, $to);
        $blob->update(['key' => $to]);
        $store->delete($from);
    }

    /** Best-effort move of a file's current object; a failure leaves it where it is (still downloadable). */
    private function moveCurrent(Workspace $ws, FileEntry $file, string $from, string $to): void
    {
        $blob = $file->current?->blob;
        if (! $blob || $blob->key() !== $from) {
            return;
        }
        try {
            $store = StorageManager::for($ws);
            if ($to === Keys::file($ws, $file->path)) {
                $this->vacate($ws, $store, $to);
            }
            $this->relocate($store, $blob, $to);
        } catch (Throwable $e) {
            report($e);
        }
    }

    public function createVersion(Workspace $ws, User $user, ?Device $device, string $path, Folder $folder, Blob $blob,
        ?string $mime, ?string $modifiedAt): FileVersion
    {
        $mime ??= self::guessMime($path);
        $file = FileEntry::firstOrNew(['workspace_id' => $ws->id, 'path' => $path]);
        $file->fill(['folder_id' => $folder->id, 'name' => Paths::name($path), 'trashed_at' => null])->save();
        $number = (int) FileVersion::where('file_id', $file->id)->max('number') + 1;
        $version = FileVersion::create([
            'file_id' => $file->id, 'blob_id' => $blob->id, 'number' => $number, 'mime' => $mime,
            'modified_at' => $modifiedAt ? Carbon::parse($modifiedAt) : now(), 'user_id' => $user->id,
            'device_id' => $device?->id,
        ]);
        $file->update(['current_version_id' => $version->id]);
        Change::create(['workspace_id' => $ws->id, 'file_id' => $file->id, 'path' => $path, 'deleted' => false,
            'version_id' => $version->id]);
        Activity::record($ws, $device ? 'file.uploaded_from_device' : 'file.uploaded', $path,
            ['version' => $number, 'size' => $blob->size], $user, $device);

        if ($blob->preview_state === null) {
            // After the response, so uploads never wait for previews (classets:previews retries later).
            $name = $file->name;
            dispatch(fn () => app(Thumbnailer::class)->make($ws, $blob, $mime, $name))->afterResponse();
        }

        return $version;
    }

    /** @throws Conflict|AccessDenied */
    public function trash(Workspace $ws, User $user, ?Device $device, FileEntry $file, ?int $expectedVersionId = null): void
    {
        if (! $this->access->canEdit($user, $file->folder)) {
            throw new AccessDenied;
        }
        if ($expectedVersionId !== null && $file->current_version_id !== $expectedVersionId) {
            throw new Conflict($file->current_version_id);
        }
        $file->update(['trashed_at' => now()]);
        Change::create(['workspace_id' => $ws->id, 'file_id' => $file->id, 'path' => $file->path, 'deleted' => true,
            'version_id' => $file->current_version_id]);
        Activity::record($ws, 'file.trashed', $file->path, [], $user, $device);
        $this->moveCurrent($ws, $file, Keys::file($ws, $file->path), Keys::trash($ws, $file->id, $file->name));
    }

    public function restore(Workspace $ws, User $user, FileEntry $file, ?FileVersion $version = null): void
    {
        if (! $this->access->canEdit($user, $file->folder)) {
            throw new AccessDenied;
        }
        if ($version && $version->file_id === $file->id && $version->id !== $file->current_version_id) {
            // Restoring an old version makes a new version with a copy of the old bytes.
            $old = $version->blob;
            if (! $old->stored) { // "Direct only": devices that still hold those bytes hand them on
                $blob = Blob::create(['workspace_id' => $ws->id, 'sha256' => $old->sha256, 'size' => $old->size,
                    'stored' => false, 'preview_state' => 'none']);
                $this->createVersion($ws, $user, null, $file->path, $file->folder, $blob, $version->mime, null);
                Activity::record($ws, 'file.version_restored', $file->path, ['from' => $version->number], $user);

                return;
            }
            Quota::check($ws, $old->size);
            $this->place($ws, $file->path, fn (BlobStore $store, string $key) => $store->copy($old->key(), $key),
                fn (Blob $blob) => $this->createVersion($ws, $user, null, $file->path, $file->folder, $blob, $version->mime, null),
                $old->sha256, $old->size);
            Activity::record($ws, 'file.version_restored', $file->path, ['from' => $version->number], $user);

            return;
        }
        if (! $file->current_version_id) {
            throw new InvalidArgumentException('This file was deleted for good.');
        }
        $file->update(['trashed_at' => null]);
        $this->moveCurrent($ws, $file, Keys::trash($ws, $file->id, $file->name), Keys::file($ws, $file->path));
        Change::create(['workspace_id' => $ws->id, 'file_id' => $file->id, 'path' => $file->path, 'deleted' => false,
            'version_id' => $file->current_version_id]);
        Activity::record($ws, 'file.restored', $file->path, [], $user);
    }

    /**
     * Delete a trashed file for good: every version's object and record, freeing its space. The
     * file row stays as a tombstone (no versions) so devices that were offline still get the delete.
     *
     * @return int bytes freed
     */
    public function purge(Workspace $ws, User $user, FileEntry $file): int
    {
        if (! $file->trashed_at || ! $this->access->canEdit($user, $file->folder)) {
            throw new AccessDenied;
        }
        $store = StorageManager::for($ws);
        $freed = 0;
        $versions = FileVersion::with('blob')->where('file_id', $file->id)->get();
        DB::transaction(function () use ($file) {
            $file->update(['current_version_id' => null]);
        });
        foreach ($versions as $v) {
            $blob = $v->blob;
            $v->delete();
            if ($blob && ! FileVersion::where('blob_id', $blob->id)->exists()) { // old blobs could be shared
                if ($blob->stored) {
                    try {
                        $store->delete($blob->key());
                    } catch (Throwable $e) {
                        report($e);
                    }
                    $freed += $blob->size;
                }
                Storage::disk('local')->delete(array_filter([$blob->thumb_path, $blob->preview_path]));
                $blob->delete();
            }
        }
        Quota::add($ws, -$freed);
        Activity::record($ws, 'file.purged', $file->path, ['bytes' => $freed], $user);

        return $freed;
    }

    /** @return array{files:int, bytes:int} */
    public function emptyTrash(Workspace $ws, User $user): array
    {
        $files = 0;
        $bytes = 0;
        foreach (FileEntry::with('folder')->where('workspace_id', $ws->id)->whereNotNull('trashed_at')
            ->whereNotNull('current_version_id')->get() as $file) {
            if ($this->access->canEdit($user, $file->folder)) {
                $bytes += $this->purge($ws, $user, $file);
                $files++;
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }

    /** @throws NotStored for a "Direct only" version: it exists on devices only */
    public function downloadLink(Workspace $ws, FileVersion $version, ?User $user = null, ?Device $device = null): string
    {
        if (! $version->blob->stored) {
            throw new NotStored;
        }
        $link = StorageManager::for($ws)->downloadLink($version->blob->key(), $version->file->name, self::LINK_TTL);
        Transfers::down($ws, $user, $device, (int) $version->blob->size);

        return $link;
    }

    /** Inline link for the viewer; falls back to a download for kinds that shouldn't open inline. */
    public function viewLink(Workspace $ws, FileVersion $version, ?User $user = null): string
    {
        $name = $version->file->name;
        $type = FileKind::inlineType(FileKind::of($version->mime, $name), $version->mime, $name);
        if ($type === null || ! $version->blob->stored) {
            return $this->downloadLink($ws, $version, $user);
        }
        $link = StorageManager::for($ws)->viewLink($version->blob->key(), $name, $type, self::LINK_TTL);
        Transfers::down($ws, $user, null, (int) $version->blob->size);

        return $link;
    }

    public static function guessMime(string $path): string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return [
            'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg', 'png' => 'image/png', 'gif' => 'image/gif',
            'webp' => 'image/webp', 'heic' => 'image/heic', 'svg' => 'image/svg+xml', 'pdf' => 'application/pdf',
            'mp4' => 'video/mp4', 'mov' => 'video/quicktime', 'txt' => 'text/plain', 'md' => 'text/markdown',
            'csv' => 'text/csv', 'zip' => 'application/zip', 'psd' => 'image/vnd.adobe.photoshop',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
        ][$ext] ?? 'application/octet-stream';
    }
}
