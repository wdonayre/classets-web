<?php

namespace App\Services;

use App\Models\FileEntry;
use App\Models\Folder;
use App\Models\Tag;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * File search for the web, desktop and phone (SPEC-storage-admin-search.md §3).
 *
 * One query string; words match the file name or a tag name (every word must match one of them).
 * Typed filters:
 *   tag:invoice            has this tag (several tag: filters = all of them)
 *   type:pdf               image · photo · video · audio · pdf · doc · text · archive · font
 *   size:>10mb  size:<1gb  size:1mb..50mb
 *   in:"Clients/Alab"      inside this folder (and below)
 *   modified:<30d          changed in the last 30 days (d, w, m, y); modified:>1y older than a year;
 *                          modified:2026-11 or 2026-11-28 that month/day
 * Results only include folders the person can see, the same check as browsing.
 * LIKE on name is fine up to ~100k files per workspace; past that use a FULLTEXT index or Meilisearch.
 */
class FileSearch
{
    public const LIMIT = 100;

    public const TYPES = [
        'image' => ['image', 'photo', 'svg'], 'photo' => ['image', 'photo'], 'video' => ['video'], 'audio' => ['audio'],
        'pdf' => ['pdf'], 'doc' => ['office', 'pdf', 'text'], 'office' => ['office'], 'text' => ['text'],
        'archive' => ['archive'], 'font' => ['font'],
    ];

    public function __construct(private Access $access) {}

    /**
     * @return array{words: list<string>, tags: list<string>, types: list<string>, size_min: ?int, size_max: ?int,
     *               in: ?string, since: ?string, before: ?string, filters: list<array{key: string, label: string, token: string}>}
     */
    public function parse(string $q): array
    {
        $out = ['words' => [], 'tags' => [], 'types' => [], 'size_min' => null, 'size_max' => null, 'in' => null,
            'since' => null, 'before' => null, 'filters' => []];
        preg_match_all('/(\w+):"([^"]*)"|(\w+):(\S+)|"([^"]*)"|(\S+)/u', $q, $m, PREG_SET_ORDER);
        foreach ($m as $t) {
            $token = $t[0];
            $key = strtolower($t[1] !== '' ? $t[1] : ($t[3] ?? ''));
            $val = $t[1] !== '' ? $t[2] : ($t[4] ?? '');
            if ($key !== '' && $this->filter($out, $key, $val, $token)) {
                continue;
            }
            $word = trim($t[5] ?? '') !== '' ? $t[5] : ($t[6] ?? $token);
            if (($word = trim($word)) !== '') {
                $out['words'][] = mb_strtolower($word);
            }
        }

        return $out;
    }

    private function filter(array &$out, string $key, string $val, string $token): bool
    {
        switch ($key) {
            case 'tag':
                if ($name = Tag::clean($val)) {
                    $out['tags'][] = $name;
                    $out['filters'][] = ['key' => 'tag', 'label' => $name, 'token' => $token];
                }

                return true;
            case 'type':
                $type = strtolower($val);
                if (isset(self::TYPES[$type])) {
                    $out['types'] = array_values(array_unique([...$out['types'], ...self::TYPES[$type]]));
                    $out['filters'][] = ['key' => 'type', 'label' => 'Type: '.$type, 'token' => $token];
                }

                return true;
            case 'size':
                if (preg_match('/^(\d+(?:\.\d+)?[kmgt]?b?)\.\.(\d+(?:\.\d+)?[kmgt]?b?)$/i', $val, $r)) {
                    $out['size_min'] = self::bytes($r[1]);
                    $out['size_max'] = self::bytes($r[2]);
                    $label = 'Size '.strtoupper($r[1]).'–'.strtoupper($r[2]);
                } elseif (preg_match('/^([<>])=?(\d+(?:\.\d+)?[kmgt]?b?)$/i', $val, $r)) {
                    $r[1] === '>' ? $out['size_min'] = self::bytes($r[2]) : $out['size_max'] = self::bytes($r[2]);
                    $label = ($r[1] === '>' ? 'Bigger than ' : 'Smaller than ').strtoupper($r[2]);
                } else {
                    return true; // unreadable size: ignore rather than search for the text
                }
                $out['filters'][] = ['key' => 'size', 'label' => $label, 'token' => $token];

                return true;
            case 'in':
                $path = trim(str_replace('\\', '/', $val), '/');
                if ($path !== '') {
                    $out['in'] = $path;
                    $out['filters'][] = ['key' => 'in', 'label' => 'In: '.$path, 'token' => $token];
                }

                return true;
            case 'modified':
                [$since, $before, $label] = $this->when($val);
                if ($since || $before) {
                    $out['since'] = $since;
                    $out['before'] = $before;
                    $out['filters'][] = ['key' => 'modified', 'label' => $label, 'token' => $token];
                }

                return true;
        }

        return false;
    }

    /** @return array{?string, ?string, string} since, before (ISO), label */
    private function when(string $val): array
    {
        $now = CarbonImmutable::now();
        if (preg_match('/^([<>])(\d+)([dwmy])$/i', $val, $r)) {
            $unit = ['d' => 'days', 'w' => 'weeks', 'm' => 'months', 'y' => 'years'][strtolower($r[3])];
            $edge = $now->sub((int) $r[2], $unit);
            $span = $r[2].' '.rtrim($unit, $r[2] === '1' ? 's' : '');

            return $r[1] === '<' ? [$edge->toIso8601String(), null, 'Changed in the last '.$span]
                : [null, $edge->toIso8601String(), 'Older than '.$span];
        }
        if (preg_match('/^(\d{4})-(\d{2})(?:-(\d{2}))?$/', $val, $r)) {
            $from = CarbonImmutable::create((int) $r[1], (int) $r[2], (int) ($r[3] ?? 1));
            $to = isset($r[3]) ? $from->addDay() : $from->addMonth();

            return [$from->toIso8601String(), $to->toIso8601String(), 'Changed '.(isset($r[3]) ? $from->format('j M Y') : $from->format('M Y'))];
        }

        return [null, null, ''];
    }

    public static function bytes(string $s): int
    {
        preg_match('/^(\d+(?:\.\d+)?)([kmgt]?)/i', $s, $r);
        $mult = ['' => 1, 'k' => 1e3, 'm' => 1e6, 'g' => 1e9, 't' => 1e12][strtolower($r[2] ?? '')];

        return (int) round((float) ($r[1] ?? 0) * $mult);
    }

    /**
     * @param  string  $sort  best · name · size · modified
     * @return array{total: int, files: \Illuminate\Support\Collection<int, FileEntry>, parsed: array}
     */
    public function run(User $user, Workspace $ws, string $q, string $sort = 'best', int $limit = self::LIMIT): array
    {
        $p = $this->parse($q);
        $folderIds = $this->visibleFolderIds($user, $ws, $p['in']);
        $query = FileEntry::query()->where('files.workspace_id', $ws->id)->whereNull('trashed_at')
            ->whereNotNull('current_version_id')->whereIn('folder_id', $folderIds ?: [0]);

        foreach ($p['words'] as $w) {
            $like = '%'.addcslashes($w, '%_\\').'%';
            $query->where(fn (Builder $b) => $b->whereRaw('LOWER(files.name) LIKE ?', [$like])
                ->orWhereHas('tags', fn (Builder $t) => $t->where('name', 'like', $like)));
        }
        foreach ($p['tags'] as $tag) {
            $query->whereHas('tags', fn (Builder $t) => $t->where('name', $tag));
        }
        if ($p['types']) {
            $query->whereIn('kind', $p['types']);
        }
        if ($p['size_min'] !== null) {
            $query->where('size', '>=', $p['size_min']);
        }
        if ($p['size_max'] !== null) {
            $query->where('size', '<=', $p['size_max']);
        }
        if ($p['since']) {
            $query->where('modified_at', '>=', $p['since']);
        }
        if ($p['before']) {
            $query->where('modified_at', '<', $p['before']);
        }

        $total = (clone $query)->count();
        match ($sort) {
            'name' => $query->orderBy('name'),
            'size' => $query->orderByDesc('size'),
            'modified' => $query->orderByDesc('modified_at'),
            default => $this->best($query, $p['words']),
        };
        $files = $query->with(['tags', 'current.blob', 'folder'])->limit($limit)->get();

        return ['total' => $total, 'files' => $files, 'parsed' => $p];
    }

    /** Names that start with the first word first, then names containing it, then tag-only matches; newest first within. */
    private function best(Builder $query, array $words): void
    {
        if ($w = $words[0] ?? null) {
            $esc = addcslashes($w, '%_\\');
            $query->orderByRaw('CASE WHEN LOWER(files.name) LIKE ? THEN 0 WHEN LOWER(files.name) LIKE ? THEN 1 ELSE 2 END', [$esc.'%', '%'.$esc.'%']);
        }
        $query->orderByDesc('modified_at');
    }

    /** Folders this person may browse, optionally only inside `$in` (by path). */
    public function visibleFolderIds(User $user, Workspace $ws, ?string $in = null): array
    {
        $folders = Folder::where('workspace_id', $ws->id)->get();
        if ($in !== null) {
            $in = mb_strtolower($in);
            $folders = $folders->filter(fn (Folder $f) => mb_strtolower($f->path) === $in || str_starts_with(mb_strtolower($f->path), $in.'/'));
        }

        return $folders->filter(fn (Folder $f) => $this->access->canView($user, $f))->pluck('id')->values()->all();
    }
}
