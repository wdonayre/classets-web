<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\CurrentWorkspace;
use App\Models\FileEntry;
use App\Models\Tag;
use App\Services\AccessDenied;
use App\Services\FileSearch;
use App\Services\Tags;
use App\Support\FileCard;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/** Search as you type, and tags (add/remove on files; the tag list for owners and admins). */
class SearchController extends Controller
{
    use CurrentWorkspace;

    public function __construct(private FileSearch $search, private Tags $tags) {}

    /** GET /search?q=&sort=best|name|size|modified */
    public function search(Request $r): JsonResponse
    {
        $ws = $this->ws($r);
        $q = mb_substr((string) $r->query('q', ''), 0, 300);
        $sort = in_array($r->query('sort'), ['best', 'name', 'size', 'modified'], true) ? $r->query('sort') : 'best';
        $res = $this->search->run($r->user(), $ws, $q, $sort);

        return response()->json([
            'q' => $q, 'total' => $res['total'], 'limit' => FileSearch::LIMIT,
            'words' => $res['parsed']['words'], 'filters' => $res['parsed']['filters'],
            'files' => $res['files']->map(fn (FileEntry $f) => FileCard::make($f))->values(),
        ]);
    }

    /** GET /tags?q= — the workspace's tags with how many files carry each (for autocomplete and filters). */
    public function tags(Request $r): JsonResponse
    {
        $ws = $this->ws($r);
        $q = Tag::clean((string) $r->query('q', ''));
        $tags = Tag::where('workspace_id', $ws->id)
            ->when($q, fn ($b) => $b->where('name', 'like', '%'.addcslashes($q, '%_\\').'%'))
            ->withCount('files')->orderByDesc('files_count')->orderBy('name')->limit(50)->get();

        return response()->json($tags->map(fn (Tag $t) => $t->toCard() + ['count' => $t->files_count])->values());
    }

    /** POST /tags/apply {file_ids[], name} — add a tag (new or existing) to one or more files. */
    public function apply(Request $r): JsonResponse
    {
        $ws = $this->ws($r);
        $data = $r->validate(['file_ids' => 'required|array|max:500', 'file_ids.*' => 'integer', 'name' => 'required|string|max:60']);
        $files = FileEntry::with('folder')->where('workspace_id', $ws->id)->whereIn('id', $data['file_ids'])->get();
        try {
            $changed = $this->tags->add($ws, $r->user(), $files, $data['name']);
        } catch (AccessDenied|InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }
        $tag = Tag::where('workspace_id', $ws->id)->where('name', Tag::clean($data['name']))->first();

        return response()->json(['changed' => $changed, 'tag' => $tag?->toCard()]);
    }

    /** POST /tags/{tag}/remove {file_ids[]} */
    public function remove(Request $r, Tag $tag): JsonResponse
    {
        $ws = $this->ws($r);
        $data = $r->validate(['file_ids' => 'required|array|max:500', 'file_ids.*' => 'integer']);
        $files = FileEntry::with('folder')->where('workspace_id', $ws->id)->whereIn('id', $data['file_ids'])->get();
        try {
            $changed = $this->tags->remove($ws, $r->user(), $files, $tag);
        } catch (AccessDenied $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['changed' => $changed]);
    }

    /** POST /settings/tags/{tag} {name?, color?} — rename (merges into an existing name) or recolour. */
    public function update(Request $r, Tag $tag)
    {
        $ws = $this->ws($r);
        $data = $r->validate(['name' => 'nullable|string|max:60', 'color' => 'nullable|integer|min:1|max:'.Tag::COLORS]);
        try {
            $result = $this->tags->update($ws, $r->user(), $tag, $data['name'] ?? null, $data['color'] ?? null);
        } catch (AccessDenied|InvalidArgumentException $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', $result->id !== $tag->id ? "Merged into “{$result->name}”." : 'Tag saved.');
    }

    /** POST /settings/tags/{tag}/delete */
    public function destroy(Request $r, Tag $tag)
    {
        $ws = $this->ws($r);
        $count = DB::table('file_tag')->where('tag_id', $tag->id)->count();
        try {
            $this->tags->delete($ws, $r->user(), $tag);
        } catch (AccessDenied $e) {
            return back()->with('error', $e->getMessage());
        }

        return back()->with('success', "Deleted the tag “{$tag->name}” from {$count} file".($count === 1 ? '' : 's').'.');
    }
}
