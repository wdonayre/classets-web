import { useEffect, useRef, useState } from 'react';
import Icon from '@/Components/Icon';
import { json } from '@/lib/http';
import { bytes, ext, when } from '@/lib/format';
import { duration, type FileMeta, type Kind, tile } from '@/lib/filekind';

export interface ViewerFile {
    id: number; name: string; size: number; version: number; version_id: number; thumb: string | null;
    kind: Kind; meta: FileMeta; inline: boolean; playable: boolean;
}

interface Info {
    id: number; mime: string | null; preview: string | null; thumb: string | null; modified_at: string | null;
    versions: { id: number; number: number; by: string | null; device: string | null; current: boolean }[];
    devices: { name: string; user: string; state: 'syncs' | 'excluded' | 'companion' }[];
}

const TEXT_LIMIT = 1024 * 1024;

/**
 * Full-screen viewer for the files of one folder. Bytes come from storage through one-file links
 * (/file/{id}/view redirects); the server's own previews are used where the browser can't show
 * the original (HEIC, RAW, TIFF, PSD), as video posters, and for Office files.
 */
export default function FileViewer({ files, index, onIndex, onClose }: {
    files: ViewerFile[]; index: number; onIndex: (i: number) => void; onClose: () => void;
}) {
    const f = files[index];
    const [info, setInfo] = useState<Info | null>(null);
    const [side, setSide] = useState(false);
    const close = useRef<HTMLButtonElement>(null);
    const strip = useRef<HTMLDivElement>(null);
    const view = `/file/${f.id}/view`;

    useEffect(() => {
        let live = true;
        setInfo(null);
        json<Info>('GET', `/file/${f.id}`).then((d) => live && setInfo(d)).catch(() => undefined);
        strip.current?.querySelector<HTMLElement>(`[data-i="${index}"]`)?.scrollIntoView({ block: 'nearest', inline: 'center' });
        return () => {
            live = false;
        };
    }, [f.id, index]);

    useEffect(() => {
        const prev = document.activeElement as HTMLElement | null;
        close.current?.focus();
        const overflow = document.body.style.overflow;
        document.body.style.overflow = 'hidden';
        return () => {
            document.body.style.overflow = overflow;
            prev?.focus?.();
        };
    }, []);

    useEffect(() => {
        function key(e: KeyboardEvent) {
            if ((e.target as HTMLElement)?.closest?.('video, audio')) return; // let media keys work
            if (e.key === 'Escape') onClose();
            else if (e.key === 'ArrowRight' && index < files.length - 1) onIndex(index + 1);
            else if (e.key === 'ArrowLeft' && index > 0) onIndex(index - 1);
            else if (e.key.toLowerCase() === 'i') setSide((s) => !s);
            else return;
            e.preventDefault();
        }
        window.addEventListener('keydown', key);
        return () => window.removeEventListener('keydown', key);
    }, [index, files.length, onClose, onIndex]);

    const facts = [
        `${index + 1} of ${files.length}`,
        bytes(f.size),
        f.meta.width && f.meta.height ? `${f.meta.width}×${f.meta.height}` : null,
        duration(f.meta.duration),
        f.meta.pages ? `${f.meta.pages} pages` : null,
        f.meta.slides ? `${f.meta.slides} slides` : null,
        `v${f.version}`,
    ].filter(Boolean).join(' · ');
    const openable = f.inline && f.kind !== 'text';

    return (
        <div className="viewer" role="dialog" aria-modal="true" aria-label={`Viewing ${f.name}`}>
            <header className="viewer-top">
                <div className="viewer-title">
                    <b>{f.name}</b>
                    <span>{facts}</span>
                </div>
                {openable && (
                    <a className="vbtn" href={view} target="_blank" rel="noopener noreferrer">
                        <Icon name="external" size={16} />
                        <span className="vbtn-label">Open original</span>
                    </a>
                )}
                <a className="vbtn vbtn-p" href={`/download/${f.version_id}`}>
                    <Icon name="download" size={16} />
                    <span className="vbtn-label">Download</span>
                </a>
                <button type="button" className={`vbtn ${side ? 'on' : ''}`} onClick={() => setSide((s) => !s)} aria-pressed={side}>
                    <Icon name="file" size={16} />
                    <span className="vbtn-label">Details</span>
                </button>
                <button ref={close} type="button" className="vbtn" onClick={onClose} aria-label="Close viewer">
                    <Icon name="x" size={16} />
                </button>
            </header>

            <div className="viewer-body">
                <div className="viewer-stage">
                    <Stage key={f.id} f={f} info={info} view={view} />
                    {index > 0 && (
                        <button type="button" className="viewer-arrow left" onClick={() => onIndex(index - 1)} aria-label="Previous file">‹</button>
                    )}
                    {index < files.length - 1 && (
                        <button type="button" className="viewer-arrow right" onClick={() => onIndex(index + 1)} aria-label="Next file">›</button>
                    )}
                </div>
                {side && (
                    <aside className="viewer-side" aria-label="File details">
                        <div className="viewer-k">Details</div>
                        <Row k="Kind" v={`${tile(f.kind).label} · ${ext(f.name)}`} />
                        <Row k="Size" v={bytes(f.size)} />
                        {f.meta.width ? <Row k="Pixels" v={`${f.meta.width} × ${f.meta.height}`} /> : null}
                        {f.meta.duration ? <Row k="Length" v={duration(f.meta.duration) ?? ''} /> : null}
                        {f.meta.pages ? <Row k="Pages" v={String(f.meta.pages)} /> : null}
                        {f.meta.slides ? <Row k="Slides" v={String(f.meta.slides)} /> : null}
                        <Row k="Changed" v={when(info?.modified_at)} />
                        {info && (
                            <>
                                <Row k="Version" v={`v${f.version}${(() => {
                                    const c = info.versions.find((v) => v.current);
                                    return c ? ` · ${c.device ? `from ${c.device}` : 'web'}` : '';
                                })()}`} />
                                <div className="viewer-k" style={{ marginTop: 8 }}>On devices</div>
                                {info.devices.length === 0 ? <p className="viewer-muted">No devices yet.</p> : info.devices.map((d) => (
                                    <Row key={d.name + d.user} k={d.name} v={d.state === 'syncs' ? 'Syncs' : d.state === 'companion' ? 'Browse only' : 'Excluded'} />
                                ))}
                            </>
                        )}
                        <div className="viewer-k" style={{ marginTop: 8 }}>Keys</div>
                        <Row k="← →" v="previous / next" />
                        <Row k="Esc" v="close" />
                        <Row k="I" v="details" />
                    </aside>
                )}
            </div>

            {files.length > 1 && (
                <div className="viewer-strip" ref={strip}>
                    {files.map((x, i) => (
                        <button key={x.id} type="button" data-i={i} className={i === index ? 'on' : ''} onClick={() => onIndex(i)} aria-label={x.name}>
                            {x.thumb ? <img src={x.thumb} alt="" loading="lazy" /> : (
                                <span style={{ background: tile(x.kind).color }}>{ext(x.name).slice(0, 4)}</span>
                            )}
                        </button>
                    ))}
                </div>
            )}
        </div>
    );
}

function Row({ k, v }: { k: string; v: string }) {
    return (
        <div className="viewer-row">
            <span>{k}</span>
            <span>{v}</span>
        </div>
    );
}

/** The middle of the viewer, by kind. */
function Stage({ f, info, view }: { f: ViewerFile; info: Info | null; view: string }) {
    const [broken, setBroken] = useState(false);
    const picture = info?.preview ?? f.thumb;

    if (f.kind === 'image' || f.kind === 'svg') {
        // Big web images have a 1600 px preview: show it, "Open original" gets the full file.
        const src = info?.preview ?? view;
        return broken ? <NoPreview f={f} picture={f.thumb} /> : <img className="viewer-img" src={src} alt={f.name} onError={() => setBroken(true)} />;
    }
    if (f.kind === 'photo') {
        if (!info) return <Loading />;
        return picture ? <img className="viewer-img" src={picture} alt={f.name} /> : <NoPreview f={f} picture={null} note="The preview for this photo isn't ready yet." />;
    }
    if (f.kind === 'pdf') {
        return <iframe className="viewer-frame" src={view} title={f.name} />;
    }
    if (f.kind === 'video') {
        if (!f.playable || broken) {
            return <NoPreview f={f} picture={picture} note="Your browser can't play this video here. Download it to watch." />;
        }
        return (
            <video className="viewer-media" src={view} poster={info?.preview ?? undefined} controls preload="metadata" onError={() => setBroken(true)}>
                <track kind="captions" />
            </video>
        );
    }
    if (f.kind === 'audio') {
        return (
            <div className="viewer-audio">
                {f.thumb ? <img src={f.thumb} alt="" /> : <span className="viewer-icon" style={{ background: tile(f.kind).color }}>{ext(f.name)}</span>}
                {f.playable && !broken ? <audio src={view} controls preload="metadata" onError={() => setBroken(true)} /> : <p className="viewer-muted">Download this file to play it.</p>}
            </div>
        );
    }
    if (f.kind === 'text') return <TextView f={f} view={view} />;
    if (f.kind === 'office' && picture) {
        return (
            <div className="viewer-office">
                <img className="viewer-img" src={picture} alt={f.name} />
                <p className="viewer-muted">This is the preview saved inside the file. Download it to open the whole document.</p>
            </div>
        );
    }

    return <NoPreview f={f} picture={null} />;
}

function Loading() {
    return <p className="viewer-muted">Loading…</p>;
}

function NoPreview({ f, picture, note }: { f: ViewerFile; picture: string | null; note?: string }) {
    return (
        <div className="viewer-none">
            {picture ? <img src={picture} alt="" /> : <span className="viewer-icon" style={{ background: tile(f.kind).color }}>{ext(f.name)}</span>}
            <b>{note ? '' : 'No preview for this kind of file'}</b>
            <p>{note ?? 'Download it to open it on your computer.'}</p>
            <a className="vbtn vbtn-p" href={`/download/${f.version_id}`}>
                <Icon name="download" size={16} />
                Download
            </a>
        </div>
    );
}

/** First 1 MB of a text file, fetched straight from storage (never run as a page). */
function TextView({ f, view }: { f: ViewerFile; view: string }) {
    const [text, setText] = useState<string | null>(null);
    const [error, setError] = useState(false);

    useEffect(() => {
        let live = true;
        fetch(view, { headers: { Range: `bytes=0-${TEXT_LIMIT - 1}` } })
            .then((r) => (r.ok ? r.arrayBuffer() : Promise.reject(new Error(String(r.status)))))
            .then((buf) => live && setText(new TextDecoder('utf-8', { fatal: false }).decode(buf.slice(0, TEXT_LIMIT))))
            .catch(() => live && setError(true));
        return () => {
            live = false;
        };
    }, [view]);

    if (error) return <NoPreview f={f} picture={null} note="Couldn't load this file. Download it instead." />;
    if (text === null) return <Loading />;
    const lines = text.split('\n');
    const cut = f.size > TEXT_LIMIT;

    return (
        <div className="viewer-text" tabIndex={0} aria-label={`Contents of ${f.name}`}>
            <pre>
                {lines.map((l, i) => (
                    <div key={i}>
                        <span className="ln" aria-hidden="true">{i + 1}</span>
                        {l || ' '}
                    </div>
                ))}
            </pre>
            {cut && <p className="viewer-muted">Showing the first 1 MB of {bytes(f.size)}. Download the file for the rest.</p>}
        </div>
    );
}
