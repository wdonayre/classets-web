<?php

namespace App\Support;

use App\Models\Blob;
use App\Models\FileEntry;
use Illuminate\Support\Facades\URL;

/** How a file is described to the grid, search results and the viewer (web and apps). */
class FileCard
{
    public static function thumbUrl(?Blob $blob): ?string
    {
        return $blob?->thumb_path ? URL::temporarySignedRoute('thumbs.show', now()->addHour(), ['blob' => $blob->id]) : null;
    }

    public static function previewUrl(?Blob $blob): ?string
    {
        return $blob?->preview_path ? URL::temporarySignedRoute('previews.show', now()->addHour(), ['blob' => $blob->id]) : null;
    }

    /** What the grid and the viewer need to know about how to show a file. */
    public static function look(FileEntry $f): array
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

    /** Needs `current.blob`, `current.user` and `tags` loaded to avoid extra queries. */
    public static function make(FileEntry $f): array
    {
        return [
            'id' => $f->id, 'name' => $f->name, 'path' => $f->path,
            'folder' => str_contains($f->path, '/') ? substr($f->path, 0, strrpos($f->path, '/')) : '',
            'size' => $f->current?->blob->size, 'mime' => $f->current?->mime,
            'version' => $f->current?->number, 'version_id' => $f->current_version_id,
            'modified_at' => $f->current?->modified_at?->toIso8601String(),
            'by' => $f->current?->user?->name,
            'thumb' => self::thumbUrl($f->current?->blob),
            'tags' => $f->relationLoaded('tags') ? $f->tags->map->toCard()->values() : [],
        ] + self::look($f);
    }
}
