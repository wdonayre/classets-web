import { Link, router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import Icon from '@/Components/Icon';
import { bytes } from '@/lib/format';
import type { SharedProps } from '@/types';

type Driver = 'builtin' | 'r2' | 'local';

interface Props extends SharedProps {
    workspace: { id: number; name: string; kind: string; clauth_org: string | null; clauth_domain: string | null; require_clauth: boolean };
    storage: {
        driver: Driver; ready: boolean; account_id: string; bucket: string; access_key_id: string; has_secret: boolean;
        folder: string | null; builtin_bucket: string | null;
    };
    drivers: Driver[];
    builtinAvailable: boolean;
    canSwitch: boolean;
    r2GuideUrl: string;
    usage: {
        current: number; versions: number; trash: number; total: number; limit: number | null; builtin_limit: number; warn_percent: number;
        files: number; estimate_usd: number;
    };
    isOwner: boolean;
    tags: { id: number; name: string; color: number; count: number }[] | null;
}

export default function Settings() {
    const { workspace, storage, drivers, canSwitch, r2GuideUrl, usage, isOwner, clauthEnabled, tags } = usePage<Props>().props;
    const personal = workspace.kind === 'personal';
    const ws = useForm({ name: workspace.name, clauth_domain: workspace.clauth_domain ?? '', require_clauth: workspace.require_clauth });
    const st = useForm({ driver: storage.driver as Driver, account_id: storage.account_id, bucket: storage.bucket, access_key_id: storage.access_key_id, secret_access_key: '' });
    const all: { id: Driver; icon: string; title: string; text: string }[] = [
        { id: 'builtin', icon: 'cloud', title: 'Built-in storage', text: `Stored by Classets. Up to ${bytes(usage.builtin_limit)}, nothing to set up.` },
        { id: 'r2', icon: 'key', title: 'Our own R2 bucket', text: 'Your Cloudflare account, no Classets limit. Cloudflare bills you (about $0.015 per GB a month after 10 GB).' },
        { id: 'local', icon: 'server', title: 'This server (testing)', text: "Kept on the web server's own disk. For development only." },
    ];
    const options = all.filter((o) => drivers.includes(o.id) || o.id === storage.driver);
    const statusBadge = (id: Driver) =>
        storage.driver === id
            ? <span className={`badge ${storage.ready ? 'b-ok' : 'b-warn'}`}>{storage.ready ? 'In use' : 'Not set up'}</span>
            : null;
    const pct = usage.limit ? Math.min(100, (usage.total / usage.limit) * 100) : 0;
    const level = pct >= 100 ? 'err' : pct >= usage.warn_percent ? 'warn' : '';
    const segment = (n: number) => `${usage.limit ? Math.min(100, (n / usage.limit) * 100) : usage.total ? (n / usage.total) * 100 : 0}%`;

    return (
        <AppLayout title="Settings">
            <div>
                <h1 className="h1">Settings</h1>
                <p className="sub" style={{ margin: '4px 0 0' }}>{isOwner ? 'Only the owner can change these.' : 'Only the owner can change these settings.'}</p>
            </div>

            <div className="form-grid">
                <section className="card card-pad" aria-labelledby="st-h">
                    <div className="row">
                        <h2 id="st-h" className="h2" style={{ flex: 1 }}>Storage</h2>
                        <span className={`badge ${storage.ready ? 'b-ok' : 'b-mute'}`}>{storage.ready ? options.find((o) => o.id === storage.driver)?.title : 'Not set up'}</span>
                    </div>
                    {personal ? (
                        <div className="stack">
                            <div className="opt on" style={{ cursor: 'default' }}>
                                <span className="opt-ic"><Icon name="cloud" size={16} /></span>
                                <span className="opt-body">
                                    <span className="h3">Free storage, {bytes(usage.limit ?? usage.builtin_limit)}</span>
                                    <span className="sup" style={{ lineHeight: '18px' }}>Included with your personal account. Nothing to set up, no keys, no bill.</span>
                                </span>
                                {statusBadge(storage.driver)}
                            </div>
                            {storage.driver !== 'builtin' && (
                                <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>This workspace still keeps its files in the bucket it used before. They move to free storage with the move tool that's coming soon.</p>
                            )}
                            <dl className="kv">
                                <dt className="sub">Your folder</dt><dd className="mono">{storage.folder ? `${storage.folder}/` : 'created on your first upload'}</dd>
                                <dt className="sub">Layout</dt><dd className="mono">{storage.folder ?? '<your folder>'}/Photos/2026/beach.jpg</dd>
                            </dl>
                            <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>Devices never get storage keys. Every upload and download uses a one-file link that expires in 10 minutes.</p>
                        </div>
                    ) : (
                    <form
                        className="stack"
                        onSubmit={(e) => {
                            e.preventDefault();
                            st.post('/settings/storage', { preserveScroll: true, onSuccess: () => st.setData('secret_access_key', '') });
                        }}
                    >
                        <fieldset disabled={!isOwner} style={{ border: 0, padding: 0, margin: 0, display: 'flex', flexDirection: 'column', gap: 12 }}>
                            <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>Devices never get storage keys. Every upload and download uses a one-file link that expires in 10 minutes.</p>
                            <div className="opt-grid" role="radiogroup" aria-label="Where files are stored">
                                {options.map((o) => {
                                    const locked = !canSwitch && o.id !== storage.driver;
                                    return (
                                        <label key={o.id} className={`opt ${st.data.driver === o.id ? 'on' : ''}`} aria-disabled={locked}>
                                            <input type="radio" name="driver" value={o.id} checked={st.data.driver === o.id} disabled={locked} onChange={() => st.setData('driver', o.id)} />
                                            <span className="opt-ic"><Icon name={o.icon} size={16} /></span>
                                            <span className="opt-body">
                                                <span className="h3">{o.title}</span>
                                                <span className="sup" style={{ lineHeight: '18px' }}>{o.text}</span>
                                            </span>
                                            {statusBadge(o.id)}
                                        </label>
                                    );
                                })}
                            </div>
                            {!canSwitch && (
                                <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>This workspace already has files, so its storage can't be switched yet. Moving files between storage options is coming soon.</p>
                            )}
                            {st.data.driver === 'builtin' && (
                                <dl className="kv">
                                    <dt className="sub">Bucket</dt><dd className="mono">{storage.builtin_bucket ?? 'this server (testing)'}</dd>
                                    <dt className="sub">Your folder</dt><dd className="mono">{storage.folder ? `${storage.folder}/` : 'created when you save'}</dd>
                                    <dt className="sub">Layout</dt><dd className="mono">{storage.folder ?? '<your folder>'}/Photos/2026/beach.jpg</dd>
                                </dl>
                            )}
                            {st.data.driver === 'r2' && (
                                <a className="guide-link" href={r2GuideUrl} target="_blank" rel="noopener noreferrer">
                                    <Icon name="key" size={16} />
                                    <span style={{ flex: 1 }}>
                                        <strong>New to R2?</strong> Follow the step-by-step guide: bucket, access key and CORS rule, about 5 minutes.
                                    </span>
                                    <Icon name="external" size={16} />
                                    <span className="sr-only">(opens in a new tab)</span>
                                </a>
                            )}
                            {st.data.driver === 'local' && (
                                <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>Files are kept on this server and handed out through the same expiring one-file links R2 would use. Good for testing only.</p>
                            )}
                            {st.data.driver === 'r2' && (
                                <>
                                    <label className="lbl" htmlFor="acc">Account ID<input id="acc" className="inp mono" value={st.data.account_id} onChange={(e) => st.setData('account_id', e.target.value)} /></label>
                                    <label className="lbl" htmlFor="bucket">Bucket<input id="bucket" className="inp mono" value={st.data.bucket} onChange={(e) => st.setData('bucket', e.target.value)} /></label>
                                    <label className="lbl" htmlFor="akid">Access key ID<input id="akid" className="inp mono" value={st.data.access_key_id} onChange={(e) => st.setData('access_key_id', e.target.value)} autoComplete="off" /></label>
                                    <label className="lbl" htmlFor="secret">
                                        Secret access key
                                        <input id="secret" className="inp mono" type="password" autoComplete="new-password" placeholder={storage.has_secret ? 'Saved. Paste a new one to replace it.' : ''} value={st.data.secret_access_key} onChange={(e) => st.setData('secret_access_key', e.target.value)} />
                                        <span className="sup" style={{ fontWeight: 400, lineHeight: '18px' }}>Stored encrypted on this server. Never shown again, never sent to devices or browsers. Use a token limited to this one bucket, and add a CORS rule allowing PUT and GET from this site for browser uploads.</span>
                                    </label>
                                    {(st.errors.account_id || st.errors.access_key_id || st.errors.secret_access_key) && <p className="err">{st.errors.account_id ?? st.errors.access_key_id ?? st.errors.secret_access_key}</p>}
                                    <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>Files are stored by their path, e.g. <span className="mono">Photos/2026/beach.jpg</span>; older versions go in <span className="mono">.versions/</span> and deleted files in <span className="mono">.trash/</span>.</p>
                                </>
                            )}
                            <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
                                <button type="submit" className="btn btn-p" disabled={st.processing}>Save storage</button>
                                {storage.driver === st.data.driver && (
                                    <button type="button" className="btn" onClick={() => router.post('/settings/storage/test', {}, { preserveScroll: true })}>Test connection</button>
                                )}
                            </div>
                        </fieldset>
                    </form>
                    )}
                </section>

                <section className="card card-pad" aria-labelledby="ws-h">
                    <div className="row">
                        <h2 id="ws-h" className="h2" style={{ flex: 1 }}>{personal ? 'Workspace' : <>Workspace &amp; sign-in</>}</h2>
                        {!personal && <span className={`badge ${clauthEnabled ? 'b-info' : 'b-mute'}`}>{clauthEnabled ? 'Clauth available' : 'Clauth not set up'}</span>}
                    </div>
                    <form
                        className="stack"
                        onSubmit={(e) => {
                            e.preventDefault();
                            ws.post('/settings/workspace', { preserveScroll: true });
                        }}
                    >
                        <fieldset disabled={!isOwner} style={{ border: 0, padding: 0, margin: 0, display: 'flex', flexDirection: 'column', gap: 12 }}>
                            <label className="lbl" htmlFor="wsname">Name<input id="wsname" className="inp" value={ws.data.name} onChange={(e) => ws.setData('name', e.target.value)} /></label>
                            <p className="sup" style={{ margin: 0 }}>
                                {personal
                                    ? <>Personal account. Need a company workspace with your own storage and Clauth sign-in? <a href="https://getclassets.com/organizations" target="_blank" rel="noopener noreferrer">Classets for organizations</a>.</>
                                    : 'Organization workspace.'}
                            </p>
                            {!personal && (
                                <>
                                    <label className="lbl" htmlFor="domain">
                                        Company email domain
                                        <input id="domain" className="inp mono" placeholder="example.com" value={ws.data.clauth_domain} onChange={(e) => ws.setData('clauth_domain', e.target.value)} />
                                    </label>
                                    {ws.errors.clauth_domain && <p className="err">{ws.errors.clauth_domain}</p>}
                                    <label className="row" htmlFor="req" style={{ gap: 8, alignItems: 'flex-start' }}>
                                        <input id="req" type="checkbox" checked={ws.data.require_clauth} onChange={(e) => ws.setData('require_clauth', e.target.checked)} style={{ marginTop: 3 }} />
                                        <span>
                                            Require Clauth for this domain
                                            <span className="sup" style={{ display: 'block' }}>Passwords for these addresses stop working; people sign in through the organization's Clauth.</span>
                                        </span>
                                    </label>
                                </>
                            )}
                            <button type="submit" className="btn btn-p" disabled={ws.processing}>Save workspace</button>
                        </fieldset>
                    </form>
                </section>

                <section className="card card-pad" aria-labelledby="use-h">
                    <div className="row" style={{ flexWrap: 'wrap' }}>
                        <h2 id="use-h" className="h2" style={{ flex: 1 }}>Usage</h2>
                        <span className="mono">{usage.limit ? `${bytes(usage.total)} of ${bytes(usage.limit)}` : bytes(usage.total)}</span>
                    </div>
                    {level && (
                        <div className={`notice notice-${level}`} role="status">
                            <Icon name="warn" size={16} />
                            <span>{level === 'err'
                                ? <><strong>Your built-in storage is full.</strong> Uploads are paused. Empty the trash or delete files you no longer need.</>
                                : <><strong>{Math.round(pct)}% of your {bytes(usage.limit)} is used.</strong> Uploads stop at {bytes(usage.limit)}.</>}</span>
                        </div>
                    )}
                    <div className="stack-bar" role="img" aria-label={`Current files ${bytes(usage.current)}, older versions ${bytes(usage.versions)}, trash ${bytes(usage.trash)}`}>
                        <span style={{ width: segment(usage.current), background: 'var(--color-accent)' }} />
                        <span style={{ width: segment(usage.versions), background: 'var(--color-info)' }} />
                        <span style={{ width: segment(usage.trash), background: 'var(--color-warning)' }} />
                    </div>
                    <div className="legend">
                        <span><i style={{ background: 'var(--color-accent)' }} />Current files <b>{bytes(usage.current)}</b></span>
                        <span><i style={{ background: 'var(--color-info)' }} />Older versions <b>{bytes(usage.versions)}</b></span>
                        <span><i style={{ background: 'var(--color-warning)' }} />Trash <b>{bytes(usage.trash)}</b></span>
                        {usage.limit && <span><i style={{ background: 'var(--color-background-muted)', boxShadow: 'inset 0 0 0 1px var(--color-border-emphasized)' }} />Free <b>{bytes(Math.max(0, usage.limit - usage.total))}</b></span>}
                    </div>
                    <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
                        <Link className="btn" href="/trash">Open Trash</Link>
                        <span className="sup">{usage.files} files</span>
                        {storage.driver === 'r2' && <span className="sup">· est. R2 cost ${usage.estimate_usd.toFixed(2)}/mo</span>}
                    </div>
                    <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>
                        {usage.limit
                            ? 'Older versions and trash count toward the limit. Thumbnails are kept on the Classets server and don\'t count.'
                            : 'Estimate from R2 list prices: first 10 GB free, then $0.015 per GB-month; downloads have no traffic fee. Check your Cloudflare bill for the real figure.'}
                    </p>
                </section>
            </div>

            {tags && (
                <section className="card card-pad" aria-labelledby="tags-h">
                    <div className="row" style={{ marginBottom: 12 }}>
                        <h2 id="tags-h" className="h2" style={{ flex: 1 }}>Tags</h2>
                    </div>
                    {tags.length === 0 ? (
                        <p className="sup" style={{ margin: 0 }}>No tags yet. Add one from a file's details, or to many files at once from search.</p>
                    ) : (
                        <div className="card list-card">
                            {tags.map((t) => <TagRow key={t.id} tag={t} />)}
                        </div>
                    )}
                    <p className="sup" style={{ margin: '10px 0 0', lineHeight: '18px' }}>
                        Renaming a tag to a name that already exists merges the two. Deleting a tag removes it from every file; the files stay.
                    </p>
                </section>
            )}
        </AppLayout>
    );
}

function TagRow({ tag }: { tag: { id: number; name: string; color: number; count: number } }) {
    const f = useForm({ name: tag.name, color: tag.color });
    const changed = f.data.name.trim() !== tag.name || f.data.color !== tag.color;
    return (
        <form
            className="list-row"
            style={{ gap: 10, flexWrap: 'wrap' }}
            onSubmit={(e) => {
                e.preventDefault();
                f.post(`/settings/tags/${tag.id}`, { preserveScroll: true });
            }}
        >
            <span className={`tag t${f.data.color}`}>{f.data.name || tag.name}</span>
            <label className="sr-only" htmlFor={`tn-${tag.id}`}>Name of tag {tag.name}</label>
            <input id={`tn-${tag.id}`} className="inp" style={{ flex: '1 1 160px', height: 32 }} value={f.data.name} onChange={(e) => f.setData('name', e.target.value)} maxLength={40} />
            <span className="row" style={{ gap: 4 }} role="radiogroup" aria-label={`Colour of tag ${tag.name}`}>
                {[1, 2, 3, 4, 5, 6].map((c) => (
                    <button
                        key={c}
                        type="button"
                        role="radio"
                        aria-checked={f.data.color === c}
                        aria-label={`Colour ${c}`}
                        className={`swatch t${c} ${f.data.color === c ? 'on' : ''}`}
                        onClick={() => f.setData('color', c)}
                    />
                ))}
            </span>
            <span className="sup" style={{ width: 70, textAlign: 'right' }}>{tag.count} file{tag.count === 1 ? '' : 's'}</span>
            <button type="submit" className="btn" disabled={!changed || f.processing}>Save</button>
            <button
                type="button"
                className="btn btn-d"
                onClick={() => {
                    if (window.confirm(`Delete the tag “${tag.name}” from ${tag.count} file${tag.count === 1 ? '' : 's'}? The files stay.`)) {
                        router.post(`/settings/tags/${tag.id}/delete`, {}, { preserveScroll: true });
                    }
                }}
            >
                Delete
            </button>
        </form>
    );
}
