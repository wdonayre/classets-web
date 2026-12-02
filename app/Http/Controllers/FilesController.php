<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentWorkspace;
use App\Models\Activity;
use App\Models\Blob;
use App\Models\Device;
use App\Models\FileEntry;
use App\Models\FileVersion;
use App\Models\Folder;
use App\Services\Access;
use App\Services\AccessDenied;
use App\Storage\StorageManager;
use App\Support\FileKind;
use App\Services\Quota;
use App\Services\QuotaFull;
use App\Storage\StorageNotSet;
use App\Services\Conflict;
use App\Services\FileService;
use App\Services\Mismatch;
use App\Services\Paths;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\URL;
use Inertia\Inertia;
use InvalidArgumentException;

class FilesController extends Controller
{
    use CurrentWorkspace;

    public function __construct(private Access $access, private FileService $files) {}

    private function thumbUrl(?Blob $blob): ?string
    {
        return $blob?->thumb_path ? URL::temporarySignedRoute('thumbs.show', now()->addHour(), ['blob' => $blob->id]) : null;
    }

    private function previewUrl(?Blob $blob): ?string
    {
        return $blob?->preview_path ? URL::temporarySignedRoute('previews.show', now()->addHour(), ['blob' => $blob->id]) : null;
    }

    /** What the grid and the viewer need to know about how to show a file. */
    private function look(FileEntry $f): array
    {
        $v = $f->current;
        $kind = FileKind::of($v?->mime, $f->name);

        return [
            'kind' => $kind,
            'meta' => $v?->blob->preview_meta ?? (object) [],
            'preview_state' => $v?->blob->preview_state,
            'inline' => FileKind::inlineType($kind, $v?->mime, $f->name) !== null,
            'playable' => FileKind::playable($kind, $f->name),
        ];
    }

    public function index(Request $r, ?string $path = null)
    {
        $ws = $this->ws($r);
        $user = $r->user();
        $folder = null;
        if ($path) {
            $folder = Folder::where('workspace_id', $ws->id)->where('path', Paths::clean($path))->first();
            abort_unless($folder && $this->access->canView($user, $folder), 404);
        }

        $children = Folder::where('workspace_id', $ws->id)->where('parent_id', $folder?->id)->orderBy('name')->get()
            ->filter(fn ($f) => $this->access->canView($user, $f))
            ->map(fn ($f) => [
                'id' => $f->id, 'name' => $f->name, 'path' => $f->path, 'travel' => $f->effectiveTravel(),
                'files' => FileEntry::where('folder_id', $f->id)->whereNull('trashed_at')->count(),
            ])->values();

        $files = $folder ? FileEntry::with('current.blob', 'current.user')->where('folder_id', $folder->id)
            ->whereNull('trashed_at')->orderBy('name')->get()->map(fn ($f) => [
                'id' => $f->id, 'name' => $f->name, 'path' => $f->path,
                'size' => $f->current?->blob->size, 'mime' => $f->current?->mime,
                'version' => $f->current?->number, 'version_id' => $f->current_version_id,
                'modified_at' => $f->current?->modified_at?->toIso8601String(),
                'by' => $f->current?->user?->name,
                'thumb' => $this->thumbUrl($f->current?->blob),
            ] + $this->look($f))->values() : [];

        $crumbs = [];
        if ($folder) {
            foreach (array_reverse($folder->lineage()) as $f) {
                $crumbs[] = ['name' => $f->name, 'path' => $f->path];
            }
        }

        $devices = Device::where('workspace_id', $ws->id)->where('status', 'active')->where('kind', 'desktop')->get();
        $syncing = $folder ? $devices->filter(fn ($d) => $this->access->deviceSyncs($d, $folder))->count() : 0;

        return Inertia::render('Files/Index', [
            'folder' => $folder ? [
                'id' => $folder->id, 'name' => $folder->name, 'path' => $folder->path,
                'travel' => $folder->effectiveTravel(), 'travelExplicit' => $folder->travel,
                'canEdit' => $this->access->canEdit($user, $folder),
            ] : null,
            'crumbs' => $crumbs,
            'folders' => $children,
            'files' => $files,
            'deviceSummary' => ['syncing' => $syncing, 'total' => $devices->count()],
            'canCreateTop' => $user->canManage($ws),
            'storageBytes' => (int) $ws->bytes_used,
            'storageLimit' => StorageManager::limit($ws),
            'warnPercent' => StorageManager::warnPercent(),
            'r2GuideUrl' => config('classets.r2_guide_url'),
            'storageReady' => StorageManager::ready($ws),
        ]);
    }

    public function details(Request $r, FileEntry $file)
    {
        $ws = $this->ws($r);
        abort_unless($file->workspace_id === $ws->id && $this->access->canView($r->user(), $file->folder), 404);

        $versions = FileVersion::with('blob', 'user', 'device')->where('file_id', $file->id)->orderByDesc('number')->get()
            ->map(fn ($v) => [
                'id' => $v->id, 'number' => $v->number, 'size' => $v->blob->size,
                'modified_at' => $v->modified_at?->toIso8601String(), 'created_at' => $v->created_at->toIso8601String(),
                'by' => $v->user?->name, 'device' => $v->device?->name, 'current' => $v->id === $file->current_version_id,
                'sha256' => $v->blob->sha256,
            ]);

        $devices = Device::with('user')->where('workspace_id', $ws->id)->where('status', 'active')->get()
            ->map(fn ($d) => [
                'name' => $d->name, 'os' => $d->os, 'kind' => $d->kind, 'user' => $d->user->name,
                'state' => $d->kind === 'mobile' ? 'companion'
                    : ($this->access->deviceSyncs($d, $file->folder) ? 'syncs' : 'excluded'),
            ]);

        $cur = $file->current;

        return response()->json([
            'id' => $file->id, 'name' => $file->name, 'path' => $file->path, 'trashed' => (bool) $file->trashed_at,
            'mime' => $cur?->mime, 'size' => $cur?->blob->size, 'key' => $cur ? $cur->blob->key() : null,
            'thumb' => $this->thumbUrl($cur?->blob), 'preview' => $this->previewUrl($cur?->blob),
            'canEdit' => $this->access->canEdit($r->user(), $file->folder),
            'version_id' => $cur?->id, 'modified_at' => $cur?->modified_at?->toIso8601String(),
            'versions' => $versions, 'devices' => $devices,
        ] + $this->look($file));
    }

    public function uploadIntent(Request $r)
    {
        $ws = $this->ws($r);
        $data = $r->validate([
            'path' => 'required|string|max:1024', 'sha256' => 'required|string|size:64', 'size' => 'required|integer|min:0',
            'mime' => 'nullable|string|max:120', 'modified_at' => 'nullable|date', 'base_version_id' => 'nullable|integer',
        ]);
        try {
            return response()->json($this->files->intent($ws, $r->user(), null, $data['path'], strtolower($data['sha256']),
                (int) $data['size'], $data['modified_at'] ?? null, $data['base_version_id'] ?? null, $data['mime'] ?? null));
        } catch (Conflict $e) {
            return response()->json(['error' => 'conflict', 'current_version_id' => $e->currentVersionId], 409);
        } catch (StorageNotSet $e) {
            return response()->json(['error' => 'storage_not_set', 'message' => $e->getMessage()], 403);
        } catch (QuotaFull $e) {
            return response()->json($e->body(), 403); // not 409: the uploader treats 409 as a retry
        } catch (AccessDenied $e) {
            return response()->json(['error' => 'forbidden', 'message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'bad_path', 'message' => $e->getMessage()], 422);
        }
    }

    public function uploadCommit(Request $r)
    {
        $ws = $this->ws($r);
        try {
            $v = $this->files->commit($ws, $r->user(), null, (string) $r->input('upload_id'));

            return response()->json(['version_id' => $v->id, 'path' => $v->file->path]);
        } catch (Mismatch) {
            return response()->json(['error' => 'mismatch', 'message' => 'The upload did not arrive intact. Try again.'], 422);
        } catch (AccessDenied $e) {
            return response()->json(['error' => 'forbidden', 'message' => $e->getMessage()], 403);
        } catch (InvalidArgumentException $e) {
            return response()->json(['error' => 'unknown_upload', 'message' => $e->getMessage()], 422);
        }
    }

    public function download(Request $r, FileVersion $version)
    {
        $ws = $this->ws($r);
        $file = $version->file;
        abort_unless($file->workspace_id === $ws->id && $this->access->canView($r->user(), $file->folder), 404);
        Activity::record($ws, 'file.downloaded', $file->path, ['version' => $version->number]);

        return redirect()->away($this->files->downloadLink($ws, $version, $r->user()));
    }

    /**
     * Opens the current version in the browser (viewer: image, PDF, video, audio, text). Redirects
     * to a one-file link that expires; kinds a browser shouldn't open inline are downloaded instead.
     */
    public function view(Request $r, FileEntry $file)
    {
        $ws = $this->ws($r);
        abort_unless($file->workspace_id === $ws->id && $file->current && $this->access->canView($r->user(), $file->folder), 404);

        return redirect()->away($this->files->viewLink($ws, $file->current, $r->user()));
    }

    public function trash(Request $r, FileEntry $file)
    {
        $ws = $this->ws($r);
        abort_unless($file->workspace_id === $ws->id, 404);
        try {
            $this->files->trash($ws, $r->user(), null, $file);
        } catch (AccessDenied $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Moved {$file->name} to Trash.");
    }

    public function restore(Request $r, FileEntry $file)
    {
        $ws = $this->ws($r);
        abort_unless($file->workspace_id === $ws->id, 404);
        $version = $r->filled('version_id') ? FileVersion::find($r->integer('version_id')) : null;
        try {
            $this->files->restore($ws, $r->user(), $file, $version);
        } catch (AccessDenied|QuotaFull|StorageNotSet|InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $version ? "Restored version {$version->number}." : "Restored {$file->name}.");
    }

    public function purge(Request $r, FileEntry $file)
    {
        $ws = $this->ws($r);
        abort_unless($file->workspace_id === $ws->id, 404);
        try {
            $freed = $this->files->purge($ws, $r->user(), $file);
        } catch (AccessDenied|StorageNotSet $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Deleted {$file->name} for good. Freed ".Quota::human($freed).'.');
    }

    public function emptyTrash(Request $r)
    {
        $ws = $this->ws($r);
        try {
            $done = $this->files->emptyTrash($ws, $r->user());
        } catch (StorageNotSet $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $done['files'] === 0 ? 'Nothing to delete.'
            : "Deleted {$done['files']} ".($done['files'] === 1 ? 'file' : 'files').' for good. Freed '.Quota::human($done['bytes']).'.');
    }

    public function createFolder(Request $r)
    {
        $ws = $this->ws($r);
        $data = $r->validate(['parent' => 'nullable|string|max:1024', 'name' => 'required|string|max:120|not_regex:#[/\\\\]#']);
        $parent = $data['parent'] ? Folder::where('workspace_id', $ws->id)->where('path', Paths::clean($data['parent']))->first() : null;
        if ($parent ? ! $this->access->canEdit($r->user(), $parent) : ! $r->user()->canManage($ws)) {
            return back()->with('error', 'You can\'t create folders here.');
        }
        $path = Paths::clean(($parent ? $parent->path.'/' : '').$data['name']);
        Paths::ensureFolder($ws, $path);
        Activity::record($ws, 'folder.created', $path);

        return redirect('/files/'.$path)->with('success', 'Folder created.');
    }

    public function setTravel(Request $r, Folder $folder)
    {
        $ws = $this->requireManager($r);
        abort_unless($folder->workspace_id === $ws->id, 404);
        $data = $r->validate(['travel' => 'nullable|in:'.implode(',', Folder::TRAVEL)]);
        $folder->update(['travel' => $data['travel'] ?: null]);
        Activity::record($ws, 'folder.travel_changed', $folder->path, ['travel' => $data['travel']]);

        return back()->with('success', 'Folder rule saved.');
    }

    public function trashIndex(Request $r)
    {
        $ws = $this->ws($r);
        $rows = FileEntry::with('folder', 'current.blob')->where('workspace_id', $ws->id)->whereNotNull('trashed_at')
            ->whereNotNull('current_version_id') // purged files stay only as tombstones
            ->orderByDesc('trashed_at')->limit(500)->get()
            ->filter(fn ($f) => $this->access->canView($r->user(), $f->folder))
            ->map(fn ($f) => ['id' => $f->id, 'name' => $f->name, 'path' => $f->path, 'size' => $f->current?->blob->size,
                'trashed_at' => $f->trashed_at->toIso8601String(), 'canEdit' => $this->access->canEdit($r->user(), $f->folder)])
            ->values();

        return Inertia::render('Files/Trash', ['files' => $rows, 'trashBytes' => Quota::breakdown($ws)['trash']]);
    }
}
