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
use App\Storage\StorageManager;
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
            throw new InvalidArgumentException('That folder does not exist.');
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
     * @throws Conflict|AccessDenied|InvalidArgumentException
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

        $blob = Blob::where('workspace_id', $ws->id)->where('sha256', $sha256)->first();
        if ($blob && $blob->size === $size) {
            $version = $this->createVersion($ws, $user, $device, $path, $folder, $blob, $mime, $modifiedAt);

            return ['action' => 'done', 'version_id' => $version->id];
        }

        $upload = Upload::create([
            'workspace_id' => $ws->id, 'user_id' => $user->id, 'device_id' => $device?->id,
            'path' => $path, 'sha256' => $sha256, 'size' => $size, 'mime' => $mime,
            'modified_at' => $modifiedAt ? Carbon::parse($modifiedAt) : null,
            'expires_at' => now()->addSeconds(self::LINK_TTL),
        ]);
        $link = StorageManager::for($ws)->uploadLink(Blob::keyFor($sha256), $size, $mime ?? 'application/octet-stream', self::LINK_TTL);

        return ['action' => 'upload', 'upload_id' => $upload->id, ...$link, 'expires_in' => self::LINK_TTL];
    }

    /** @throws InvalidArgumentException when the upload is unknown, expired or the bytes don't match */
    public function commit(Workspace $ws, User $user, ?Device $device, string $uploadId): FileVersion
    {
        $upload = Upload::where('id', $uploadId)->where('workspace_id', $ws->id)->where('user_id', $user->id)->first();
        if (! $upload || $upload->completed_at) {
            throw new InvalidArgumentException('Unknown upload.');
        }
        $store = StorageManager::for($ws);
        $key = Blob::keyFor($upload->sha256);
        $size = $store->size($key);
        $hash = $size === null ? null : $store->sha256($key);
        if ($size !== (int) $upload->size || ($hash !== null && $hash !== $upload->sha256)) {
            throw new Mismatch;
        }
        $folder = $this->targetFolder($ws, $user, $upload->path);

        return DB::transaction(function () use ($ws, $user, $device, $upload, $folder) {
            $blob = Blob::firstOrCreate(['workspace_id' => $ws->id, 'sha256' => $upload->sha256], ['size' => $upload->size]);
            $version = $this->createVersion($ws, $user, $device, $upload->path, $folder, $blob, $upload->mime,
                $upload->modified_at?->toIso8601String());
            $upload->update(['completed_at' => now()]);

            return $version;
        });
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

        if (str_starts_with($mime, 'image/') && ! $blob->thumb_path) {
            dispatch(fn () => app(Thumbnailer::class)->make($ws, $blob))->afterResponse();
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
    }

    public function restore(Workspace $ws, User $user, FileEntry $file, ?FileVersion $version = null): void
    {
        if (! $this->access->canEdit($user, $file->folder)) {
            throw new AccessDenied;
        }
        if ($version && $version->file_id === $file->id && $version->id !== $file->current_version_id) {
            // Restoring an old version makes a new version with the old bytes.
            $this->createVersion($ws, $user, null, $file->path, $file->folder, $version->blob, $version->mime, null);
            Activity::record($ws, 'file.version_restored', $file->path, ['from' => $version->number], $user);

            return;
        }
        $file->update(['trashed_at' => null]);
        Change::create(['workspace_id' => $ws->id, 'file_id' => $file->id, 'path' => $file->path, 'deleted' => false,
            'version_id' => $file->current_version_id]);
        Activity::record($ws, 'file.restored', $file->path, [], $user);
    }

    public function downloadLink(Workspace $ws, FileVersion $version): string
    {
        return StorageManager::for($ws)->downloadLink($version->blob->key(), $version->file->name, self::LINK_TTL);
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
