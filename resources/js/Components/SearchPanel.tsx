import { useEffect, useRef, useState } from 'react';
import FileViewer, { type ViewerFile } from '@/Components/FileViewer';
import Icon from '@/Components/Icon';
import { TagChip, type TagCard, TagInput } from '@/Components/TagEditor';
import { json } from '@/lib/http';
import { ago, bytes, ext } from '@/lib/format';
import { tile } from '@/lib/filekind';

export interface SearchFile extends ViewerFile { path: string; folder: string; modified_at: string | null; tags: TagCard[] }
interface Filter { key: string; label: string; token: string }
interface Result { q: string; total: number; limit: number; words: string[]; filters: Filter[]; files: SearchFile[] }

const SORTS = [['best', 'Best match'], ['modified', 'Newest first'], ['size', 'Largest first'], ['name', 'Name']] as const;
const TYPES = [['', 'Type: any'], ['image', 'Images'], ['video', 'Videos'], ['audio', 'Audio'], ['pdf', 'PDFs'], ['doc', 'Documents'], ['text', 'Text and code'], ['archive', 'Archives']];
const SIZES = [['', 'Size: any'], ['size:>10mb', 'Bigger than 10 MB'], ['size:>100mb', 'Bigger than 100 MB'], ['size:>1gb', 'Bigger than 1 GB'], ['size:<1mb', 'Smaller than 1 MB']];
const WHEN = [['', 'Changed: any time'], ['modified:<1d', 'Today'], ['modified:<7d', 'Last 7 days'], ['modified:<30d', 'Last 30 days'], ['modified:<1y', 'Last year'], ['modified:>1y', 'Older than a year']];

/** Removes one filter token from the query, tidying spaces. */
function without(q: string, token: string) {
    return q.replace(token, ' ').replace(/\s+/g, ' ').trim();
}

/** Puts a typed filter into the query, replacing an earlier one of the same kind. */
function withFilter(q: string, key: string, token: string) {
    const re = new RegExp(`(^|\\s)${key}:("[^"]*"|\\S+)`, 'gi');
    const base = q.replace(re, ' ').replace(/\s+/g, ' ').trim();
    return token ? `${base} ${token}`.trim() : base;
}

/** "Invoice-2026.pdf" with each searched word highlighted. */
function Highlight({ text, words }: { text: string; words: string[] }) {
    const ws = words.filter(Boolean).map((w) => w.replace(/[.*+?^${}()|[\]\\]/g, '\\$&'));
    if (!ws.length) return <>{text}</>;
    const parts = text.split(new RegExp(`(${ws.join('|')})`, 'gi'));
    return <>{parts.map((p, i) => (i % 2 ? <mark key={i}>{p}</mark> : p))}</>;
}

/**
 * Search as you type for the Files page. Every keystroke cancels the previous request, so a slow
 * answer can never overwrite a newer one. Typed filters live in the query text, so a search can be
 * shared as a link (?q=…).
 */
export default function SearchPanel({ q, setQ, folderPath }: { q: string; setQ: (q: string) => void; folderPath: string | null }) {
    const [sort, setSort] = useState('best');
    const [res, setRes] = useState<Result | null>(null);
    const [loading, setLoading] = useState(false);
    const [error, setError] = useState<string | null>(null);
    const [picked, setPicked] = useState<Set<number>>(new Set());
    const [viewing, setViewing] = useState<number | null>(null);
    const [note, setNote] = useState<string | null>(null);
    const [tags, setTags] = useState<TagCard[]>([]);
    const [reload, setReload] = useState(0);
    const ctl = useRef<AbortController | null>(null);

    useEffect(() => {
        ctl.current?.abort();
        const c = new AbortController();
        ctl.current = c;
        setLoading(true);
        const t = setTimeout(() => {
            fetch(`/search?q=${encodeURIComponent(q)}&sort=${sort}`, { headers: { Accept: 'application/json' }, signal: c.signal, credentials: 'same-origin' })
                .then((r) => (r.ok ? r.json() : Promise.reject(new Error(r.status === 429 ? 'Searching too fast. Wait a moment.' : `Search failed (${r.status}).`))))
                .then((d: Result) => {
                    setRes(d);
                    setError(null);
                    setLoading(false);
                    setPicked((p) => new Set([...p].filter((id) => d.files.some((f) => f.id === id))));
                })
                .catch((e: Error) => {
                    if (e.name === 'AbortError') return;
                    setError(e.message);
                    setLoading(false);
                });
        }, 180);
        return () => {
            clearTimeout(t);
            c.abort();
        };
    }, [q, sort, reload]);

    useEffect(() => {
        fetch('/tags', { headers: { Accept: 'application/json' } }).then((r) => r.json()).then(setTags).catch(() => undefined);
    }, [reload]);

    const files = res?.files ?? [];
    const has = (key: string) => res?.filters.find((f) => f.key === key);
    const typeNow = (q.match(/(?:^|\s)type:(\S+)/i) ?? [])[1] ?? '';
    const sizeNow = (q.match(/(?:^|\s)(size:\S+)/i) ?? [])[1] ?? '';
    const whenNow = (q.match(/(?:^|\s)(modified:\S+)/i) ?? [])[1] ?? '';
    const inHere = folderPath ? q.includes(`in:"${folderPath}"`) : false;
    const allPicked = files.length > 0 && files.every((f) => picked.has(f.id));

    async function tagPicked(name: string) {
        try {
            const r = await json<{ changed: number; tag: TagCard }>('POST', '/tags/apply', { file_ids: [...picked], name });
            setNote(`Tagged ${r.changed} file${r.changed === 1 ? '' : 's'} “${r.tag.name}”.`);
            setReload((n) => n + 1);
        } catch (e) {
            setNote((e as Error).message);
        }
    }

    return (
        <div className="stack search-panel">
            <div className="filters" role="group" aria-label="Search filters">
                {res?.filters.map((f) => (
                    <span key={f.token} className="chip on">
                        {f.key === 'tag' && <Icon name="tag" size={14} />}
                        {f.label}
                        <button type="button" onClick={() => setQ(without(q, f.token))} aria-label={`Remove filter ${f.label}`}>
                            <Icon name="x" size={12} />
                        </button>
                    </span>
                ))}
                {!has('type') && (
                    <select className="sel chip-sel" aria-label="Type" value={typeNow} onChange={(e) => setQ(withFilter(q, 'type', e.target.value ? `type:${e.target.value}` : ''))}>
                        {TYPES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                    </select>
                )}
                {!has('size') && (
                    <select className="sel chip-sel" aria-label="Size" value={sizeNow} onChange={(e) => setQ(withFilter(q, 'size', e.target.value))}>
                        {SIZES.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                    </select>
                )}
                {!has('modified') && (
                    <select className="sel chip-sel" aria-label="Changed" value={whenNow} onChange={(e) => setQ(withFilter(q, 'modified', e.target.value))}>
                        {WHEN.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                    </select>
                )}
                {tags.length > 0 && (
                    <select
                        className="sel chip-sel"
                        aria-label="Add a tag filter"
                        value=""
                        onChange={(e) => e.target.value && setQ(`${q} tag:${e.target.value.includes(' ') ? `"${e.target.value}"` : e.target.value}`.trim())}
                    >
                        <option value="">+ Tag</option>
                        {tags.filter((t) => !res?.filters.some((f) => f.key === 'tag' && f.label === t.name)).map((t) => (
                            <option key={t.id} value={t.name}>{t.name} ({t.count})</option>
                        ))}
                    </select>
                )}
                {folderPath && !has('in') && (
                    <button type="button" className={`chip ${inHere ? 'on' : ''}`} onClick={() => setQ(`${q} in:"${folderPath}"`.trim())}>
                        Only in this folder
                    </button>
                )}
                <span style={{ flex: 1 }} />
                <label className="row sup" style={{ gap: 6 }}>
                    Sort
                    <select className="sel" value={sort} onChange={(e) => setSort(e.target.value)}>
                        {SORTS.map(([v, l]) => <option key={v} value={v}>{l}</option>)}
                    </select>
                </label>
            </div>

            <p className="sup" style={{ margin: 0 }} aria-live="polite">
                {error ? <span className="err">{error}</span>
                    : !res ? 'Searching…'
                    : res.total === 0 ? 'No files match. Only folders you can see are searched.'
                    : <>{res.total} file{res.total === 1 ? '' : 's'} match{res.total === 1 ? 'es' : ''}{res.total > res.limit ? `; showing the first ${res.limit}` : ''}. Only folders you can see are searched.{loading ? ' Updating…' : ''}</>}
            </p>

            {picked.size > 0 && (
                <div className="card bulk-bar">
                    <strong>{picked.size} selected</strong>
                    <div style={{ flex: '1 1 220px', maxWidth: 320 }}>
                        <TagInput onPick={tagPicked} placeholder="Tag selected files…" />
                    </div>
                    <button type="button" className="btn" onClick={() => setPicked(new Set())}>Clear</button>
                    {note && <span className="sup" role="status">{note}</span>}
                </div>
            )}

            {files.length > 0 && (
                <div className="card results-wrap">
                    <table className="results">
                        <thead>
                            <tr>
                                <th className="pick">
                                    <input
                                        type="checkbox"
                                        aria-label="Select all results"
                                        checked={allPicked}
                                        onChange={() => setPicked(allPicked ? new Set() : new Set(files.map((f) => f.id)))}
                                    />
                                </th>
                                <th>Name</th>
                                <th className="col-tags">Tags</th>
                                <th className="num">Size</th>
                                <th className="col-when">Changed</th>
                            </tr>
                        </thead>
                        <tbody>
                            {files.map((f, i) => (
                                <tr key={f.id} className={picked.has(f.id) ? 'on' : ''}>
                                    <td className="pick">
                                        <input
                                            type="checkbox"
                                            aria-label={`Select ${f.name}`}
                                            checked={picked.has(f.id)}
                                            onChange={() => setPicked((p) => {
                                                const n = new Set(p);
                                                n.has(f.id) ? n.delete(f.id) : n.add(f.id);
                                                return n;
                                            })}
                                        />
                                    </td>
                                    <td>
                                        <button type="button" className="result-name" onClick={() => setViewing(i)}>
                                            <span className="result-icon">
                                                {f.thumb ? <img src={f.thumb} alt="" loading="lazy" /> : <span style={{ background: tile(f.kind).color }}>{ext(f.name).slice(0, 4)}</span>}
                                            </span>
                                            <span className="result-text">
                                                <b><Highlight text={f.name} words={res?.words ?? []} /></b>
                                                <span className="sup mono">{f.folder || 'All files'}</span>
                                                <span className="result-tags-inline">{f.tags.map((t) => <TagChip key={t.id} tag={t} />)}</span>
                                            </span>
                                        </button>
                                    </td>
                                    <td className="col-tags">
                                        <span className="row" style={{ gap: 4, flexWrap: 'wrap' }}>{f.tags.map((t) => <TagChip key={t.id} tag={t} />)}</span>
                                    </td>
                                    <td className="num mono">{bytes(f.size)}</td>
                                    <td className="col-when sub">{ago(f.modified_at)}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}

            <div className="well sup" style={{ lineHeight: '20px' }}>
                <span className="eyebrow" style={{ display: 'block' }}>You can also type filters</span>
                <span className="mono">tag:invoice · type:pdf · size:&gt;10mb · size:1mb..50mb · in:"Clients/Northwind" · modified:&lt;30d</span>
            </div>

            {viewing !== null && files[viewing] && (
                <FileViewer files={files} index={viewing} onIndex={setViewing} onClose={() => setViewing(null)} />
            )}
        </div>
    );
}
