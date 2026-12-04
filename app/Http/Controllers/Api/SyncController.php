<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Activity;
use App\Models\Change;
use App\Models\Device;
use App\Models\FileEntry;
use App\Models\FileVersion;
use App\Models\Folder;
use App\Models\Pairing;
use App\Services\FileSearch;
use App\Services\Access;
use App\Services\AccessDenied;
use App\Services\QuotaFull;
use App\Storage\StorageNotSet;
use App\Services\Conflict;
use App\Services\FileService;
use App\Services\Mismatch;
use App\Services\NotStored;
use App\Services\Pairings;
use App\Services\Paths;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;

/** The sync API from docs/api.md. Every rule comes from Access and FileService. */
class SyncController extends Controller
{
    public function __construct(private Access $access, private FileService $files, private Pairings $pairings) {}

    private function device(Request $r): Device
    {
        return $r->attributes->get('device');
    }

    // ---- Pairing (unauthenticated) --------------------------------------------------------

    public function pairStart(Request $r): JsonResponse
    {
        $data = $r->validate([
            'name' => 'required|string|max:100',
            'os' => 'required|in:windows,macos,linux,ios,android',
            'kind' => 'nullable|in:desktop,mobile',
            'app_version' => 'nullable|string|max:40',
            'public_key' => 'required|string|max:100',
        ]);
        $raw = base64_decode($data['public_key'], true);
        if ($raw === false || strlen($raw) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            return response()->json(['error' => 'bad_public_key'], 422);
        }
        $p = $this->pairings->start($data, $r->ip());

        return response()->json([
            'pairing_id' => $p->id,
            'user_code' => $p->user_code,
            'verification_url' => url('/approve?code='.$p->user_code),
            'expires_in' => Pairings::TTL,
            'interval' => 3,
        ], 201);
    }

    public function pairPoll(Request $r): JsonResponse
    {
        $p = Pairing::find($r->input('pairing_id'));
        if (! $p) {
            return response()->json(['status' => 'expired'], 410);
        }
        if ($p->status === 'approved') {
            $claimed = $this->pairings->claim($p);

            return $claimed ? response()->json($claimed) : response()->json(['status' => 'claimed'], 410);
        }
        if (in_array($p->status, ['denied', 'claimed'], true)) {
            return response()->json(['status' => $p->status], 410);
        }
        if ($p->isExpired()) {
            return response()->json(['status' => 'expired'], 410);
        }

        return response()->json(['status' => 'pending'], 202);
    }

    // ---- Device endpoints ------------------------------------------------------------------

    public function me(Request $r): JsonResponse
    {
        $d = $this->device($r);

        return response()->json([
            'device' => $d->only(['id', 'name', 'status', 'kind']),
            'user' => $d->user->only(['id', 'name', 'email']),
            'workspace' => $d->workspace->only(['id', 'name', 'kind']),
            'role' => $d->user->roleIn($d->workspace),
        ]);
    }

    public function folders(Request $r): JsonResponse
    {
        return response()->json(['folders' => $this->access->deviceFolders($this->device($r))]);
    }

    public function changes(Request $r): JsonResponse
    {
        $d = $this->device($r);
        $since = max(0, (int) $r->query('since', 0));
        $limit = min(1000, max(1, (int) $r->query('limit', 500)));

        $rows = Change::where('workspace_id', $d->workspace_id)->where('id', '>', $since)->orderBy('id')
            ->limit($limit + 1)->get();
        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);

        $folderCache = [];
        $out = [];
        foreach ($rows as $c) {
            $file = FileEntry::find($c->file_id);
            if (! $file) {
                continue;
            }
            $folderCache[$file->folder_id] ??= $this->access->deviceSyncs($d, $file->folder);
            if (! $folderCache[$file->folder_id]) {
                continue;
            }
            $v = FileVersion::with('blob')->find($c->version_id);
            $out[] = $c->deleted
                ? ['id' => $c->id, 'path' => $c->path, 'deleted' => true, 'version_id' => $c->version_id]
                : ['id' => $c->id, 'path' => $c->path, 'deleted' => false, 'version_id' => $c->version_id,
                    'sha256' => $v?->blob->sha256, 'size' => $v?->blob->size, 'stored' => (bool) ($v?->blob->stored ?? true),
                    'modified_at' => $v?->modified_at?->toIso8601ZuluString()];
        }

        return response()->json([
            'changes' => $out,
            'cursor' => $rows->last()?->id ?? $since,
            'has_more' => $hasMore,
        ]);
    }

    public function intent(Request $r): JsonResponse
    {
        $d = $this->device($r);
        $data = $r->validate([
            'path' => 'required|string|max:1024',
            'sha256' => 'required|string|size:64',
            'size' => 'required|integer|min:0',
            'modified_at' => 'nullable|date',
            'base_version_id' => 'nullable|integer',
        ]);
        try {
            if ($d->kind !== 'mobile') {
                $folder = $this->files->targetFolder($d->workspace, $d->user, Paths::clean($data['path']));
                if (! $this->access->travelsToDevices($folder) || $this->access->deviceMode($d, $folder) === 'off') {
                    return response()->json(['error' => 'forbidden'], 403);
                }
                if ($folder->effectiveTravel() === 'direct_only') {
                    // Never stored in the cloud: record the version, the bytes stay on devices.
                    $v = $this->files->recordDirect($d->workspace, $d->user, $d, $data['path'], strtolower($data['sha256']),
                        (int) $data['size'], $data['modified_at'] ?? null, $data['base_version_id'] ?? null);

                    return response()->json(['action' => 'done', 'version_id' => $v->id, 'stored' => false]);
                }
            } elseif ($this->files->targetFolder($d->workspace, $d->user, Paths::clean($data['path']))->effectiveTravel() === 'direct_only') {
                // A phone holds no synced copy to serve from, and the bytes may never reach the cloud.
                return response()->json(['error' => 'direct_only'], 403);
            }

            return response()->json($this->files->intent($d->workspace, $d->user, $d, $data['path'], strtolower($data['sha256']),
                (int) $data['size'], $data['modified_at'] ?? null, $data['base_version_id'] ?? null));
        } catch (Conflict $e) {
            return response()->json(['error' => 'conflict', 'current_version_id' => $e->currentVersionId], 409);
        } catch (StorageNotSet) {
            return response()->json(['error' => 'storage_not_set'], 403);
        } catch (QuotaFull $e) {
            return response()->json($e->body(), 403);
        } catch (AccessDenied) {
            return response()->json(['error' => 'forbidden'], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'bad_path', 'message' => $e->getMessage()], 422);
        }
    }

    public function commit(Request $r): JsonResponse
    {
        $d = $this->device($r);
        try {
            $v = $this->files->commit($d->workspace, $d->user, $d, (string) $r->input('upload_id'));

            return response()->json(['version_id' => $v->id, 'path' => $v->file->path]);
        } catch (Mismatch) {
            return response()->json(['error' => 'mismatch'], 422);
        } catch (AccessDenied) {
            return response()->json(['error' => 'forbidden'], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'unknown_upload', 'message' => $e->getMessage()], 422);
        }
    }

    public function download(Request $r, int $versionId): JsonResponse
    {
        $d = $this->device($r);
        $v = FileVersion::with('file.folder', 'blob')->find($versionId);
        if (! $v || $v->file->workspace_id !== $d->workspace_id || ! $this->access->canView($d->user, $v->file->folder)) {
            return response()->json(['error' => 'not_found'], 404);
        }
        if ($d->kind !== 'mobile' && ! $this->access->travelsToDevices($v->file->folder)) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        try {
            return response()->json(['url' => $this->files->downloadLink($d->workspace, $v, $d->user, $d), 'expires_in' => FileService::LINK_TTL]);
        } catch (NotStored) {
            return response()->json(['error' => 'not_stored'], 409); // on devices only: fetch it directly
        }
    }

    public function delete(Request $r): JsonResponse
    {
        $d = $this->device($r);
        $path = Paths::clean((string) $r->input('path'));
        $file = FileEntry::where('workspace_id', $d->workspace_id)->where('path', $path)->whereNull('trashed_at')->first();
        if (! $file) {
            return response()->json(['ok' => true]); // already gone
        }
        try {
            $this->files->trash($d->workspace, $d->user, $d, $file, $r->integer('version_id') ?: null);

            return response()->json(['ok' => true]);
        } catch (Conflict $e) {
            return response()->json(['error' => 'conflict', 'current_version_id' => $e->currentVersionId], 409);
        } catch (AccessDenied) {
            return response()->json(['error' => 'forbidden'], 403);
        }
    }

    public function heartbeat(Request $r): JsonResponse
    {
        $d = $this->device($r);
        $d->forceFill(['stats' => [
            'pending_up' => (int) $r->input('pending_up', 0),
            'pending_down' => (int) $r->input('pending_down', 0),
            'local_bytes' => (int) $r->input('local_bytes', 0),
            'app_version' => $r->input('app_version'),
            'at' => now()->toIso8601String(),
        ]])->saveQuietly();

        return response()->json(['ok' => true]);
    }

    // ---- Mobile companion -------------------------------------------------------------------

    public function browse(Request $r): JsonResponse
    {
        $d = $this->device($r);
        $user = $d->user;
        $path = trim((string) $r->query('path', ''), '/');
        $parent = $path === '' ? null : Folder::where('workspace_id', $d->workspace_id)->where('path', Paths::clean($path))->first();
        if ($path !== '' && (! $parent || ! $this->access->canView($user, $parent))) {
            return response()->json(['error' => 'not_found'], 404);
        }
        $folders = Folder::where('workspace_id', $d->workspace_id)->where('parent_id', $parent?->id)->orderBy('name')->get()
            ->filter(fn ($f) => $this->access->canView($user, $f))
            ->map(fn ($f) => ['name' => $f->name, 'path' => $f->path])->values();
        $files = $parent ? FileEntry::with('current.blob')->where('folder_id', $parent->id)->whereNull('trashed_at')
            ->orderBy('name')->get()->map(fn ($f) => [
                'name' => $f->name, 'path' => $f->path, 'size' => $f->current?->blob->size,
                'version_id' => $f->current_version_id, 'modified_at' => $f->current?->modified_at?->toIso8601ZuluString(),
                'thumb_url' => $f->current?->blob->thumb_path
                    ? URL::temporarySignedRoute('thumbs.show', now()->addHour(), ['blob' => $f->current->blob_id])
                    : null,
            ])->values() : [];

        return response()->json(['path' => $path, 'folders' => $folders, 'files' => $files,
            'can_upload' => $parent ? $this->access->canEdit($user, $parent) : false]);
    }

    /** Same search as the web Files page, for the desktop and phone apps (this device's person). */
    public function search(Request $r, FileSearch $search): JsonResponse
    {
        $d = $this->device($r);
        $q = mb_substr((string) $r->query('q', ''), 0, 300);
        $sort = in_array($r->query('sort'), ['best', 'name', 'size', 'modified'], true) ? $r->query('sort') : 'best';
        $res = $search->run($d->user, $d->workspace, $q, $sort);

        return response()->json([
            'q' => $q, 'total' => $res['total'], 'filters' => $res['parsed']['filters'],
            'files' => $res['files']->map(fn ($f) => [
                'name' => $f->name, 'path' => $f->path, 'size' => $f->size, 'kind' => $f->kind,
                'version_id' => $f->current_version_id, 'modified_at' => $f->modified_at?->toIso8601ZuluString(),
                'tags' => $f->tags->pluck('name')->values(),
                'thumb_url' => $f->current?->blob->thumb_path
                    ? URL::temporarySignedRoute('thumbs.show', now()->addHour(), ['blob' => $f->current->blob_id]) : null,
            ])->values(),
        ]);
    }

    public function pendingPairings(Request $r): JsonResponse
    {
        $d = $this->device($r);
        if (! $d->user->canManage($d->workspace)) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        $rows = Pairing::with('user')->where('workspace_id', $d->workspace_id)->where('status', 'requested')
            ->where('expires_at', '>', now())->latest()->get()
            ->map(fn ($p) => ['user_code' => $p->user_code, 'name' => $p->name, 'os' => $p->os, 'kind' => $p->kind,
                'requested_by' => $p->user?->name, 'created_at' => $p->created_at->toIso8601ZuluString()]);

        return response()->json(['pairings' => $rows]);
    }

    /**
     * A code an owner/admin can act on from a phone: a member's request in this workspace, or a
     * fresh code shown on a device in front of them (it then joins this workspace as theirs).
     */
    private function actionablePairing(Device $d, string $code): ?Pairing
    {
        $p = Pairing::where('user_code', Pairings::normalizeCode($code))
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('status', 'requested')->where('workspace_id', $d->workspace_id))
                ->orWhere(fn ($q) => $q->where('status', 'pending')->whereNull('workspace_id')))
            ->first();

        return $p && ! $p->isExpired() ? $p : null;
    }

    /** Shows which device a typed code belongs to, so the person can check before approving. */
    public function lookupPairing(Request $r, string $code): JsonResponse
    {
        $d = $this->device($r);
        if (! $d->user->canManage($d->workspace)) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        $p = $this->actionablePairing($d, $code);
        if (! $p) {
            return response()->json(['error' => 'not_found'], 404);
        }

        return response()->json(['user_code' => $p->user_code, 'name' => $p->name, 'os' => $p->os, 'kind' => $p->kind,
            'requested_by' => $p->user?->name, 'created_at' => $p->created_at->toIso8601ZuluString()]);
    }

    public function approvePairing(Request $r, string $code): JsonResponse
    {
        $d = $this->device($r);
        if (! $d->user->canManage($d->workspace)) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        $p = $this->actionablePairing($d, $code);
        if (! $p) {
            return response()->json(['error' => 'not_found'], 404);
        }
        $owner = $p->status === 'requested' && $p->user ? $p->user : $d->user;
        $device = $this->pairings->approve($p, $d->workspace, $d->user, $owner);
        Activity::record($d->workspace, 'device.approved_from_phone', $device->name, [], $d->user, $d);

        return response()->json(['device_id' => $device->id]);
    }

    public function denyPairing(Request $r, string $code): JsonResponse
    {
        $d = $this->device($r);
        if (! $d->user->canManage($d->workspace)) {
            return response()->json(['error' => 'forbidden'], 403);
        }
        $p = Pairing::where('user_code', Pairings::normalizeCode($code))->where('workspace_id', $d->workspace_id)->first();
        if ($p) {
            $this->pairings->deny($p, $d->user);
        }

        return response()->json(['ok' => true]);
    }
}
