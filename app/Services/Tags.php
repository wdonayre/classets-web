<?php

namespace App\Services;

use App\Models\Activity;
use App\Models\FileEntry;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Tagging rules: people with Can edit on a file's folder add and remove its tags; View only can see
 * and search them. Owners and admins manage the workspace's tag list (rename, recolour, merge, delete).
 * Tags stay on the file through new versions, trash and restore.
 */
class Tags
{
    public function __construct(private Access $access) {}

    /** Finds a tag by name, creating it (next colour in turn) when it's new. */
    public function findOrCreate(Workspace $ws, string $name): Tag
    {
        $clean = Tag::clean($name);
        if ($clean === null) {
            throw new InvalidArgumentException('Use letters or numbers for a tag.');
        }
        $tag = Tag::where('workspace_id', $ws->id)->where('name', $clean)->first();
        if ($tag) {
            return $tag;
        }
        $count = Tag::where('workspace_id', $ws->id)->count();

        return Tag::create(['workspace_id' => $ws->id, 'name' => $clean, 'color' => ($count % Tag::COLORS) + 1]);
    }

    /**
     * @param  iterable<FileEntry>  $files
     * @return int how many files changed
     *
     * @throws AccessDenied when the person can't edit one of the files
     */
    public function add(Workspace $ws, User $user, iterable $files, string $name): int
    {
        $files = collect($files);
        $this->mayEdit($ws, $user, $files);
        $tag = $this->findOrCreate($ws, $name);
        $changed = 0;
        foreach ($files as $f) {
            $changed += count($f->tags()->syncWithoutDetaching([$tag->id])['attached']);
        }
        if ($changed) {
            Activity::record($ws, 'tags.added', $tag->name, ['files' => $changed], $user);
        }

        return $changed;
    }

    /** @param iterable<FileEntry> $files */
    public function remove(Workspace $ws, User $user, iterable $files, Tag $tag): int
    {
        $files = collect($files);
        abort_unless($tag->workspace_id === $ws->id, 404);
        $this->mayEdit($ws, $user, $files);
        $changed = DB::table('file_tag')->where('tag_id', $tag->id)->whereIn('file_id', $files->pluck('id'))->delete();
        if ($changed) {
            Activity::record($ws, 'tags.removed', $tag->name, ['files' => $changed], $user);
        }

        return $changed;
    }

    /** Rename (merging into an existing tag of that name) and/or recolour. Owners and admins only. */
    public function update(Workspace $ws, User $user, Tag $tag, ?string $name, ?int $color): Tag
    {
        $this->mayManage($ws, $user, $tag);
        if ($color !== null) {
            $tag->color = max(1, min(Tag::COLORS, $color));
        }
        if ($name !== null) {
            $clean = Tag::clean($name);
            if ($clean === null) {
                throw new InvalidArgumentException('Use letters or numbers for a tag.');
            }
            $other = Tag::where('workspace_id', $ws->id)->where('name', $clean)->where('id', '!=', $tag->id)->first();
            if ($other) {
                // Merge: move this tag's files onto the existing one, then drop this tag.
                DB::transaction(function () use ($tag, $other) {
                    $ids = DB::table('file_tag')->where('tag_id', $tag->id)->pluck('file_id');
                    $other->files()->syncWithoutDetaching($ids->all());
                    $tag->delete();
                });
                Activity::record($ws, 'tags.merged', $other->name, ['from' => $tag->name], $user);

                return $other;
            }
            $old = $tag->name;
            $tag->name = $clean;
            if ($old !== $clean) {
                Activity::record($ws, 'tags.renamed', $clean, ['from' => $old], $user);
            }
        }
        $tag->save();

        return $tag;
    }

    public function delete(Workspace $ws, User $user, Tag $tag): void
    {
        $this->mayManage($ws, $user, $tag);
        $tag->delete(); // file_tag rows go with it (cascade)
        Activity::record($ws, 'tags.deleted', $tag->name, [], $user);
    }

    private function mayEdit(Workspace $ws, User $user, $files): void
    {
        foreach ($files as $f) {
            if ($f->workspace_id !== $ws->id || ! $this->access->canEdit($user, $f->folder)) {
                throw new AccessDenied('You can only tag files in folders you can edit.');
            }
        }
    }

    private function mayManage(Workspace $ws, User $user, Tag $tag): void
    {
        abort_unless($tag->workspace_id === $ws->id, 404);
        if (! $user->canManage($ws)) {
            throw new AccessDenied('Only owners and admins can change the tag list.');
        }
    }
}
