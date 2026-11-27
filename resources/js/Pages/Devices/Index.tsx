import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import Icon from '@/Components/Icon';
import AppLayout from '@/Layouts/AppLayout';
import { TRAVEL_LABEL, ago, bytes, when } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Rule { folder_id: number; name: string; travel: string; mode: 'sync' | 'on_demand' | 'off' | 'blocked'; locked: boolean }
interface Device {
    id: string; name: string; os: string; kind: string; status: string; online: boolean; user: string; app_version: string | null;
    last_seen_at: string | null; last_ip: string | null; fingerprint: string; stats: { pending_up?: number; pending_down?: number; local_bytes?: number } | null;
    wipe_on_revoke: boolean; created_at: string; rules: Rule[];
}
interface Props extends SharedProps {
    devices: Device[];
    pending: { user_code: string; name: string; os: string; kind: string; requested_by: string | null; created_at: string }[];
    canManage: boolean;
}

const OS: Record<string, string> = { windows: 'Windows', macos: 'macOS', linux: 'Linux', ios: 'iPhone / iPad', android: 'Android' };

export default function DevicesIndex() {
    const { devices, pending, canManage } = usePage<Props>().props;
    const [selectedId, setSelectedId] = useState<string | null>(devices[0]?.id ?? null);
    const [wipe, setWipe] = useState(true);
    const [confirming, setConfirming] = useState<string | null>(null);
    const d = devices.find((x) => x.id === selectedId) ?? null;

    const badge = (x: Device) =>
        x.status === 'revoked' ? <span className="badge b-err">Revoked</span>
            : x.online ? <span className="badge b-ok">Online</span>
                : <span className="badge b-mute">Offline</span>;

    const aside = d && (
        <aside className="page-aside" aria-label="Device details">
            <div className="row" style={{ alignItems: 'flex-start' }}>
                <div style={{ flex: 1 }}>
                    <h2 className="h2">{d.name}</h2>
                    <div className="sup">{OS[d.os] ?? d.os} · {d.user} · added {when(d.created_at)}</div>
                </div>
                {badge(d)}
            </div>
            <dl style={{ display: 'grid', gridTemplateColumns: 'repeat(2, minmax(0, 1fr))', gap: '10px 16px', margin: 0 }}>
                <div><dt className="sup">Device key</dt><dd className="mono" style={{ margin: 0 }}>ed25519 · {d.fingerprint}</dd></div>
                <div><dt className="sup">App</dt><dd style={{ margin: 0 }}>{d.app_version ?? '—'}</dd></div>
                <div><dt className="sup">Last seen</dt><dd style={{ margin: 0 }}>{ago(d.last_seen_at)}</dd></div>
                <div><dt className="sup">Last address</dt><dd className="mono" style={{ margin: 0 }}>{d.last_ip ?? '—'}</dd></div>
                <div><dt className="sup">On device</dt><dd style={{ margin: 0 }}>{bytes(d.stats?.local_bytes ?? 0)}</dd></div>
                <div><dt className="sup">Waiting</dt><dd style={{ margin: 0 }}>{(d.stats?.pending_up ?? 0) + (d.stats?.pending_down ?? 0)} files</dd></div>
            </dl>

            {d.kind === 'mobile' ? (
                <p className="sub" style={{ margin: 0 }}>Phones and tablets browse, upload and approve devices. They don't keep folders in sync.</p>
            ) : (
                <section>
                    <div className="eyebrow" style={{ marginBottom: 8 }}>What this device gets</div>
                    {d.rules.length === 0 ? (
                        <p className="sup" style={{ margin: 0 }}>{d.user} has no folders yet. Give them access on Users &amp; access.</p>
                    ) : (
                        <div className="card list-card">
                            {d.rules.map((r) => (
                                <div key={r.folder_id} className="list-row" style={{ flexWrap: 'wrap' }}>
                                    <span style={{ flex: '1 1 120px' }}>
                                        <span className="h3" style={{ display: 'block', fontSize: 13 }}>{r.name}</span>
                                        <span className="sup">{r.mode === 'blocked' ? `${TRAVEL_LABEL[r.travel]}: never on devices` : r.locked ? 'Locked by admin' : TRAVEL_LABEL[r.travel]}</span>
                                    </span>
                                    {r.mode !== 'blocked' && d.status === 'active' && (
                                        <span className="seg" role="group" aria-label={`Sync rule for ${r.name}`}>
                                            {(['sync', 'on_demand', 'off'] as const).map((m) => (
                                                <button
                                                    key={m}
                                                    type="button"
                                                    className={r.mode === m ? 'on' : ''}
                                                    disabled={r.locked && !canManage}
                                                    onClick={() => router.post(`/devices/${d.id}/rules`, { folder_id: r.folder_id, mode: m }, { preserveScroll: true })}
                                                >
                                                    {m === 'sync' ? 'Sync' : m === 'on_demand' ? 'On demand' : "Don't sync"}
                                                </button>
                                            ))}
                                        </span>
                                    )}
                                </div>
                            ))}
                        </div>
                    )}
                </section>
            )}

            {d.status === 'active' && (
                <div className="stack" style={{ marginTop: 'auto', paddingTop: 16, borderTop: '1px solid var(--color-border)', gap: 10 }}>
                    <label className="row" htmlFor="wipe" style={{ gap: 8, alignItems: 'flex-start' }}>
                        <input id="wipe" type="checkbox" checked={wipe} onChange={(e) => setWipe(e.target.checked)} style={{ marginTop: 3 }} />
                        Remove synced files from this device when it is revoked
                    </label>
                    {confirming === d.id ? (
                        <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
                            <span className="sub" style={{ flex: '1 1 160px' }}>Revoke {d.name}? It stops syncing at once.</span>
                            <button type="button" className="btn btn-d" onClick={() => router.post(`/devices/${d.id}/revoke`, { wipe }, { preserveScroll: true, onFinish: () => setConfirming(null) })}>Yes, revoke</button>
                            <button type="button" className="btn" onClick={() => setConfirming(null)}>Cancel</button>
                        </div>
                    ) : (
                        <button type="button" className="btn btn-d" onClick={() => setConfirming(d.id)}>Revoke device</button>
                    )}
                </div>
            )}
        </aside>
    );

    return (
        <AppLayout title="Devices" aside={aside}>
            <div className="head-row">
                <div>
                    <h1 className="h1">Devices</h1>
                    <p className="sub" style={{ margin: '4px 0 0' }}>
                        {devices.filter((x) => x.status === 'active').length} active · {devices.filter((x) => x.online).length} online. Each one has its own key and can be cut off on its own.
                    </p>
                </div>
                <Link className="btn" href="/approve">
                    <Icon name="plus" size={16} />
                    Approve a device code
                </Link>
            </div>

            {pending.map((p) => (
                <div key={p.user_code} className="row" style={{ flexWrap: 'wrap', padding: '12px 14px', borderRadius: 12, background: 'var(--color-warning-muted)', color: 'var(--color-text-warning)' }}>
                    <Icon name="monitor" />
                    <span style={{ flex: '1 1 300px' }}>
                        <strong>{p.name} is waiting for approval.</strong> Code <span className="mono">{p.user_code}</span>, requested by {p.requested_by ?? 'someone'} {ago(p.created_at)}.
                    </span>
                    {canManage && (
                        <span className="row" style={{ gap: 8 }}>
                            <button type="button" className="btn btn-p" onClick={() => router.post(`/pairings/${p.user_code}/approve`)}>Approve</button>
                            <button type="button" className="btn" onClick={() => router.post(`/pairings/${p.user_code}/deny`)}>Deny</button>
                        </span>
                    )}
                </div>
            ))}

            {devices.length === 0 ? (
                <div className="card empty">
                    No devices yet. Install the Classets app on a computer or phone and sign in; it shows a code you approve here.
                </div>
            ) : (
                <div className="card tbl-wrap">
                    <table className="tbl" style={{ minWidth: 720 }}>
                        <thead>
                            <tr><th className="th">Device</th><th className="th">Person</th><th className="th">Status</th><th className="th">On device</th><th className="th">Last seen</th><th className="th">App</th></tr>
                        </thead>
                        <tbody>
                            {devices.map((x) => (
                                <tr key={x.id} onClick={() => setSelectedId(x.id)} style={{ cursor: 'pointer', background: x.id === selectedId ? 'var(--color-background-muted)' : undefined }}>
                                    <td className="td">
                                        <button type="button" className="row link-btn" style={{ gap: 10, color: 'inherit', fontWeight: 400 }} onClick={() => setSelectedId(x.id)}>
                                            <Icon name="monitor" size={16} />
                                            <span style={{ textAlign: 'left' }}>
                                                <span className="h3" style={{ display: 'block' }}>{x.name}</span>
                                                <span className="sup">{OS[x.os] ?? x.os}{x.kind === 'mobile' ? ' · companion' : ''}</span>
                                            </span>
                                        </button>
                                    </td>
                                    <td className="td">{x.user}</td>
                                    <td className="td">{badge(x)}</td>
                                    <td className="td mono">{bytes(x.stats?.local_bytes ?? 0)}</td>
                                    <td className="td sub">{ago(x.last_seen_at)}</td>
                                    <td className="td mono">{x.app_version ?? '—'}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppLayout>
    );
}
