import { Link, router, usePage } from '@inertiajs/react';
import { DragEvent, useEffect, useRef, useState } from 'react';
import FileViewer from '@/Components/FileViewer';
import Icon from '@/Components/Icon';
import SearchPanel from '@/Components/SearchPanel';
import { FileTags, TagChip, type TagCard } from '@/Components/TagEditor';
import AppLayout from '@/Layouts/AppLayout';
import { json } from '@/lib/http';
import { TRAVEL_BADGE, TRAVEL_LABEL, ago, bytes, ext, when } from '@/lib/format';
import { type FileMeta, type Kind, tile, tileFact } from '@/lib/filekind';
import { uploadFile } from '@/lib/upload';
import type { SharedProps } from '@/types';

interface FolderInfo { id: number; name: string; path: string; travel: string; travelExplicit: string | null; canEdit: boolean }
interface FolderCard { id: number; name: string; path: string; travel: string; files: number }
interface FileCard {
    id: number; name: string; path: string; size: number; mime: string; version: number; version_id: number; modified_at: string; by: string | null; thumb: string | null;
    kind: Kind; meta: FileMeta; inline: boolean; playable: boolean; preview_state: string | null; tags: TagCard[];
}
interface Details {
    id: number; name: string; path: string; mime: string | null; size: number | null; key: string | null; thumb: string | null; canEdit: boolean; tags: TagCard[];
    versions: { id: number; number: number; size: number; modified_at: string; created_at: string; by: string | null; device: string | null; current: boolean; sha256: string }[];
    devices: { name: string; os: string; kind: string; user: string; state: 'syncs' | 'excluded' | 'companion' }[];
}
interface Props extends SharedProps {
    folder: FolderInfo | null; crumbs: { name: string; path: string }[]; folders: FolderCard[]; files: FileCard[];
    deviceSummary: { syncing: number; total: number }; canCreateTop: boolean; storageBytes: number; storageLimit: number | null; warnPercent: number; storageReady: boolean; r2GuideUrl: string;
}

type Job = { name: string; progress: number; error?: string };

export default function FilesIndex() {
    const { folder, crumbs, folders, files, deviceSummary, canCreateTop, storageBytes, storageLimit, warnPercent, storageReady, r2GuideUrl, auth } = usePage<Props>().props;
    const usedPct = storageLimit ? (storageBytes / storageLimit) * 100 : 0;
    const storageFull = storageLimit !== null && storageBytes >= storageLimit;
    const [selected, setSelected] = useState<number | null>(null);
    const [viewing, setViewing] = useState<number | null>(null); // index into files
    const [q, setQ] = useState(() => (typeof window === 'undefined' ? '' : new URLSearchParams(window.location.search).get('q') ?? ''));
    const [refresh, setRefresh] = useState(0);
    const searchBox = useRef<HTMLInputElement>(null);
    const searching = q.trim() !== '';

    // Keep ?q= in the address so a search can be shared or reloaded.
    useEffect(() => {
        const url = new URL(window.location.href);
        if (searching) url.searchParams.set('q', q);
        else url.searchParams.delete('q');
        window.history.replaceState(window.history.state, '', url.toString());
    }, [q, searching]);

    // "/" jumps to the search box from anywhere on the page.
    useEffect(() => {
        function key(e: KeyboardEvent) {
            const t = e.target as HTMLElement;
            if (e.key === '/' && !t.closest('input, textarea, select, [contenteditable]')) {
                e.preventDefault();
                searchBox.current?.focus();
            }
        }
        window.addEventListener('keydown', key);
        return () => window.removeEventListener('keydown', key);
    }, []);
    const [details, setDetails] = useState<Details | null>(null);
    const [jobs, setJobs] = useState<Job[]>([]);
    const [over, setOver] = useState(false);
    const [newFolder, setNewFolder] = useState<string | null>(null);
    const input = useRef<HTMLInputElement>(null);
    const canManage = auth?.role === 'owner' || auth?.role === 'admin';
    const canUpload = !!folder?.canEdit && storageReady && !storageFull;

    useEffect(() => {
        setSelected(null);
        setDetails(null);
        setViewing(null);
    }, [folder?.path]);

    useEffect(() => {
        if (selected === null) {
            setDetails(null);
            return;
        }
        let live = true;
        json<Details>('GET', `/file/${selected}`).then((d) => live && setDetails(d));
        return () => {
            live = false;
        };
    }, [selected, files, refresh]);

    async function upload(list: FileList | File[]) {
        if (!folder) return;
        const arr = Array.from(list);
        setJobs(arr.map((f) => ({ name: f.name, progress: 0 })));
        for (let i = 0; i < arr.length; i++) {
            try {
                await uploadFile(folder.path, arr[i], (p) => setJobs((js) => js.map((j, k) => (k === i ? { ...j, progress: p } : j))));
            } catch (e) {
                setJobs((js) => js.map((j, k) => (k === i ? { ...j, error: (e as Error).message } : j)));
            }
        }
        router.reload({ only: ['files', 'folders', 'storageBytes'] });
        setTimeout(() => setJobs((js) => js.filter((j) => j.error)), 2500);
    }

    function onDrop(e: DragEvent) {
        e.preventDefault();
        setOver(false);
        if (canUpload && e.dataTransfer.files.length) upload(e.dataTransfer.files);
    }

    const aside = details && (
        <aside className="page-aside" aria-label="File details">
            <button
                type="button"
                className="preview preview-btn"
                onClick={() => { const i = files.findIndex((x) => x.id === details.id); if (i >= 0) setViewing(i); }}
                aria-label={`Open ${details.name}`}
            >
                {details.thumb ? <img src={details.thumb} alt="" /> : <span className="mono" style={{ fontSize: 14, fontWeight: 600 }}>{ext(details.name)}</span>}
            </button>
            <div>
                <h2 className="h2" style={{ wordBreak: 'break-word' }}>{details.name}</h2>
                <div className="sup">{bytes(details.size)} · {details.versions.length} version{details.versions.length === 1 ? '' : 's'}</div>
            </div>
            <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
                {details.versions[0] && (
                    <a className="btn btn-p" href={`/download/${details.versions.find((v) => v.current)?.id ?? details.versions[0].id}`}>
                        <Icon name="download" size={16} />
                        Download
                    </a>
                )}
                {details.canEdit && (
                    <button
                        type="button"
                        className="btn btn-d"
                        onClick={() => router.post(`/file/${details.id}/trash`, {}, { onSuccess: () => setSelected(null) })}
                    >
                        <Icon name="trash" size={16} />
                        Move to Trash
                    </button>
                )}
                <button type="button" className="btn icon-btn" aria-label="Close details" onClick={() => setSelected(null)}>
                    <Icon name="x" size={16} />
                </button>
            </div>
            <div className="well sup" style={{ lineHeight: '18px' }}>Download opens a one-time link that expires in 10 minutes.</div>

            <FileTags
                fileId={details.id}
                tags={details.tags}
                canEdit={details.canEdit}
                onChange={() => {
                    setRefresh((n) => n + 1);
                    router.reload({ only: ['files'] });
                }}
            />

            <section>
                <div className="eyebrow" style={{ marginBottom: 8 }}>On devices</div>
                {details.devices.length === 0 ? (
                    <p className="sup" style={{ margin: 0 }}>No devices yet. Approve one on the Devices page.</p>
                ) : (
                    <div className="card list-card">
                        {details.devices.map((d) => (
                            <div key={d.name + d.user} className="list-row">
                                <span style={{ flex: 1 }}>
                                    {d.name} <span className="sub">· {d.user}</span>
                                </span>
                                <span className={`badge ${d.state === 'syncs' ? 'b-ok' : 'b-mute'}`}>
                                    {d.state === 'syncs' ? 'Syncs' : d.state === 'companion' ? 'Browse only' : 'Excluded'}
                                </span>
                            </div>
                        ))}
                    </div>
                )}
            </section>

            <section>
                <div className="eyebrow" style={{ marginBottom: 8 }}>Versions</div>
                <div className="stack" style={{ gap: 8 }}>
                    {details.versions.map((v) => (
                        <div key={v.id} className="row" style={{ gap: 8, alignItems: 'flex-start' }}>
                            <span className="mono" style={{ width: 30 }}>v{v.number}</span>
                            <span style={{ flex: 1 }}>
                                {when(v.created_at)}
                                <span className="sup" style={{ display: 'block' }}>
                                    {v.by ?? 'someone'}{v.device ? ` · from ${v.device}` : ' · web'} · {bytes(v.size)}
                                </span>
                            </span>
                            {v.current ? (
                                <span className="badge b-ok">Current</span>
                            ) : (
                                <span className="row" style={{ gap: 8 }}>
                                    <a href={`/download/${v.id}`} className="sup">Get</a>
                                    {details.canEdit && (
                                        <button type="button" className="link-btn sup" onClick={() => router.post(`/file/${details.id}/restore`, { version_id: v.id })}>
                                            Restore
                                        </button>
                                    )}
                                </span>
                            )}
                        </div>
                    ))}
                </div>
            </section>

            {details.key && (
                <section className="sup">
                    <div className="eyebrow" style={{ marginBottom: 4 }}>Stored as</div>
                    <div className="mono" style={{ fontSize: 12, color: 'var(--color-text-primary)', wordBreak: 'break-all' }}>{details.key}</div>
                    <div>SHA-256 checked on upload</div>
                </section>
            )}
        </aside>
    );

    return (
        <AppLayout title={folder?.name ?? 'Files'} aside={aside}>
            <div className="head-row">
                <div>
                    <nav aria-label="Breadcrumb" className="crumbs">
                        <Link href="/files">All files</Link>
                        {crumbs.map((c, i) => (
                            <span key={c.path} className="row" style={{ gap: 6 }}>
                                <span>/</span>
                                {i === crumbs.length - 1 ? <span style={{ color: 'var(--color-text-primary)' }}>{c.name}</span> : <Link href={`/files/${c.path}`}>{c.name}</Link>}
                            </span>
                        ))}
                    </nav>
                    <h1 className="h1" style={{ marginTop: 4 }}>{folder?.name ?? 'All files'}</h1>
                </div>
                <div className="row" style={{ gap: 8, flexWrap: 'wrap', flex: '1 1 420px', justifyContent: 'flex-end' }}>
                    <label className="search-box" htmlFor="file-search">
                        <Icon name="search" size={16} />
                        <span className="sr-only">Search files</span>
                        <input
                            id="file-search"
                            ref={searchBox}
                            type="search"
                            value={q}
                            onChange={(e) => setQ(e.target.value)}
                            onKeyDown={(e) => e.key === 'Escape' && setQ('')}
                            placeholder="Search names and tags"
                            autoComplete="off"
                        />
                        {!q && <kbd aria-hidden="true">/</kbd>}
                    </label>
                    {(folder ? folder.canEdit : canCreateTop) && (
                        <button type="button" className="btn" onClick={() => setNewFolder('')}>
                            <Icon name="folderPlus" size={16} />
                            New folder
                        </button>
                    )}
                    {canUpload && (
                        <>
                            <input ref={input} type="file" multiple hidden onChange={(e) => e.target.files && upload(e.target.files)} />
                            <button type="button" className="btn btn-p" onClick={() => input.current?.click()}>
                                <Icon name="upload" size={16} />
                                Upload
                            </button>
                        </>
                    )}
                </div>
            </div>

            {searching && <SearchPanel q={q} setQ={setQ} folderPath={folder?.path ?? null} />}

            {!searching && !storageReady && (
                <div className="card card-pad row" role="status" style={{ gap: 10 }}>
                    <Icon name="shield" size={16} />
                    <span style={{ flex: 1 }}>
                        {auth?.workspace?.kind === 'personal'
                            ? 'Your free storage is being switched on. Uploads open shortly.'
                            : auth?.role === 'owner'
                            ? <>Connect your Cloudflare R2 bucket to start uploading. <Link href="/settings">Open Settings</Link> · <a href={r2GuideUrl} target="_blank" rel="noopener noreferrer">How to set up R2</a></>
                            : 'Uploads open once the owner connects cloud storage.'}
                    </span>
                </div>
            )}

            {!searching && storageReady && storageLimit !== null && usedPct >= warnPercent && (
                <div className={`notice ${storageFull ? 'notice-err' : 'notice-warn'}`} role="status">
                    <Icon name="warn" size={16} />
                    <span style={{ flex: 1 }}>
                        {storageFull
                            ? <><strong>Your {bytes(storageLimit)} of built-in storage is full.</strong> New uploads from the web and your devices are paused; downloads still work.</>
                            : <><strong>{Math.round(usedPct)}% of your {bytes(storageLimit)} is used.</strong> Uploads stop at {bytes(storageLimit)}.</>}
                        {' '}<Link href="/trash">Empty the trash</Link>{auth?.role === 'owner' && auth?.workspace?.kind !== 'personal' && <> or see <Link href="/settings">storage options</Link></>}.
                    </span>
                </div>
            )}

            {!searching && newFolder !== null && (
                <form
                    className="card row"
                    style={{ padding: 12, gap: 8, flexWrap: 'wrap' }}
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.post('/folders', { parent: folder?.path ?? null, name: newFolder }, { onSuccess: () => setNewFolder(null) });
                    }}
                >
                    <label htmlFor="nf" className="sub">New folder in {folder?.name ?? 'All files'}</label>
                    <input id="nf" className="inp" autoFocus value={newFolder} onChange={(e) => setNewFolder(e.target.value)} placeholder="Folder name" style={{ flex: '1 1 200px' }} />
                    <button type="submit" className="btn btn-p" disabled={!newFolder.trim()}>Create</button>
                    <button type="button" className="btn" onClick={() => setNewFolder(null)}>Cancel</button>
                </form>
            )}

            {!searching && folder && (
                <div className="well row" style={{ flexWrap: 'wrap', padding: '12px 14px' }}>
                    <Icon name="shield" />
                    <span className="sub" style={{ flex: '1 1 300px' }}>
                        <span className={`badge ${TRAVEL_BADGE[folder.travel]}`} style={{ marginRight: 8 }}>{TRAVEL_LABEL[folder.travel]}</span>
                        {folder.travel === 'hidden' || folder.travel === 'web_only'
                            ? 'Never copied to devices.'
                            : `Syncs to ${deviceSummary.syncing} of ${deviceSummary.total} device${deviceSummary.total === 1 ? '' : 's'}.`}
                        {!folder.canEdit && ' You can view and download here, but not change files.'}
                    </span>
                    {canManage && (
                        <label className="row sup" style={{ gap: 6 }} htmlFor="travel">
                            How it travels
                            <select
                                id="travel"
                                className="sel"
                                value={folder.travelExplicit ?? ''}
                                onChange={(e) => router.post(`/folders/${folder.id}/travel`, { travel: e.target.value || null }, { preserveScroll: true })}
                            >
                                <option value="">Same as parent</option>
                                {Object.entries(TRAVEL_LABEL).map(([k, v]) => (
                                    <option key={k} value={k}>{v}</option>
                                ))}
                            </select>
                        </label>
                    )}
                </div>
            )}

            {!searching && jobs.length > 0 && (
                <div className="card progress" style={{ padding: 12 }} aria-live="polite">
                    {jobs.map((j) => (
                        <div key={j.name} className="row" style={{ gap: 10 }}>
                            <span style={{ flex: '0 1 220px', whiteSpace: 'nowrap', overflow: 'hidden', textOverflow: 'ellipsis' }}>{j.name}</span>
                            {j.error ? <span className="err">{j.error}</span> : (
                                <span className="bar" style={{ flex: 1 }}>
                                    <span style={{ width: `${Math.round(j.progress * 100)}%`, background: 'var(--color-info)' }} />
                                </span>
                            )}
                        </div>
                    ))}
                </div>
            )}

            {!searching && folders.length > 0 && (
                <>
                    <div className="eyebrow">Folders</div>
                    <div className="grid-folders">
                        {folders.map((f) => (
                            <Link key={f.id} href={`/files/${f.path}`} className="card folder-card">
                                <Icon name="folder" />
                                <span style={{ flex: 1, minWidth: 0 }}>
                                    <span className="h3" style={{ display: 'block' }}>{f.name}</span>
                                    <span className="sup">
                                        {f.files} file{f.files === 1 ? '' : 's'}
                                        {f.travel !== 'cloud_direct' && ` · ${TRAVEL_LABEL[f.travel]}`}
                                    </span>
                                </span>
                            </Link>
                        ))}
                    </div>
                </>
            )}

            {!searching && folder && (
                <div
                    onDragOver={(e) => {
                        e.preventDefault();
                        if (canUpload) setOver(true);
                    }}
                    onDragLeave={() => setOver(false)}
                    onDrop={onDrop}
                    className="stack"
                >
                    <div className="row" style={{ gap: 8 }}>
                        <span className="eyebrow">Files</span>
                        <span className="sup">· click a file to open it</span>
                    </div>
                    {files.length === 0 ? (
                        <div className={`drop ${over ? 'over' : ''}`}>
                            {canUpload ? 'Drop files here, or use Upload.' : 'No files here yet.'}
                        </div>
                    ) : (
                        <>
                            {canUpload && <div className={`drop ${over ? 'over' : ''}`} style={{ padding: 10 }}>Drop files anywhere here to upload</div>}
                            <div className="grid-files">
                                {files.map((f, i) => {
                                    const fact = tileFact(f.kind, f.meta);
                                    return (
                                    <button
                                        key={f.id}
                                        type="button"
                                        className={`card file-card ${selected === f.id ? 'on' : ''}`}
                                        onClick={() => { setSelected(f.id); setViewing(i); }}
                                        aria-label={`Open ${f.name}`}
                                    >
                                        <div className={`file-thumb ${f.thumb || f.kind === 'svg' ? 'has-pic' : ''}`}>
                                            {f.thumb ? <img src={f.thumb} alt="" loading="lazy" />
                                                : f.kind === 'svg' ? <img src={`/file/${f.id}/view`} alt="" loading="lazy" className="contain" />
                                                : <span className="kind-tile" style={{ background: tile(f.kind).color }}>{ext(f.name)}</span>}
                                            {f.kind === 'video' && f.thumb && <span className="play-dot" aria-hidden="true" />}
                                            {fact && <span className="thumb-fact">{fact}</span>}
                                            {!f.thumb && f.preview_state === null && ['image', 'photo', 'pdf', 'video', 'office'].includes(f.kind) && <span className="thumb-fact">Making preview…</span>}
                                        </div>
                                        <div className="file-meta">
                                            <div className="file-name">{f.name}</div>
                                            <div className="sup">{bytes(f.size)} · {ago(f.modified_at)}</div>
                                            {f.tags.length > 0 && (
                                                <div className="tile-tags">
                                                    {f.tags.slice(0, 3).map((t) => <TagChip key={t.id} tag={t} />)}
                                                    {f.tags.length > 3 && <span className="sup">+{f.tags.length - 3}</span>}
                                                </div>
                                            )}
                                        </div>
                                    </button>
                                    );
                                })}
                            </div>
                        </>
                    )}
                </div>
            )}

            {!searching && !folder && folders.length === 0 && (
                <div className="card empty">
                    {canCreateTop ? 'Create your first folder to start.' : 'Nothing is shared with you yet. Ask an owner or admin for access.'}
                </div>
            )}

            <p className="sup" style={{ margin: 0 }}>{bytes(storageBytes)} stored in this workspace.</p>

            {viewing !== null && files[viewing] && (
                <FileViewer
                    files={files}
                    index={viewing}
                    onIndex={(i) => { setViewing(i); setSelected(files[i].id); }}
                    onClose={() => setViewing(null)}
                />
            )}
        </AppLayout>
    );
}
