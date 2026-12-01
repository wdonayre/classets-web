import { Link, router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { DRIVER_LABEL, UsageCell } from '@/Components/AdminTotals';
import { ago, bytes } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Ws {
    id: number; name: string; kind: string; role: string; driver: string; ready: boolean; folder: string | null;
    used: number; limit: number | null; own_limit: number | null; people: number; devices: number; files: number; up: number; down: number;
    owner: { id: number; name: string; email: string } | null;
}
interface Dev {
    id: string; name: string; os: string; kind: string; app_version: string | null; status: string; workspace: string | null;
    last_seen: string | null; added: string; up: number; down: number;
}
interface Props extends SharedProps {
    person: { id: number; name: string; email: string; is_superadmin: boolean; joined: string; last_sign_in: string | null };
    workspaces: Ws[]; devices: Dev[]; web: { up: number; down: number };
    series: { day: string; up: number; down: number }[]; days: number; defaultLimit: number;
}

/** One single-series bar chart per measure (small multiples, shared day axis), with hover readout. */
function DayBars({ title, series, pick }: { title: string; series: Props['series']; pick: (d: Props['series'][number]) => number }) {
    const [hover, setHover] = useState<number | null>(null);
    const max = Math.max(1, ...series.map(pick));
    const total = series.reduce((s, d) => s + pick(d), 0);
    const shown = hover !== null ? series[hover] : null;
    return (
        <figure className="daybars">
            <figcaption className="row" style={{ gap: 8 }}>
                <span className="h3" style={{ flex: 1 }}>{title}</span>
                <span className="mono" aria-live="polite">{shown ? `${shown.day}: ${bytes(pick(shown))}` : `${bytes(total)} total`}</span>
            </figcaption>
            <div className="daybars-plot" role="img" aria-label={`${title}: ${bytes(total)} over ${series.length} days`} onMouseLeave={() => setHover(null)}>
                {series.map((d, i) => (
                    <span key={d.day} className={`daybar ${hover === i ? 'on' : ''}`} onMouseEnter={() => setHover(i)}>
                        <i style={{ height: pick(d) ? `${Math.max(4, (pick(d) / max) * 100)}%` : 0 }} />
                    </span>
                ))}
            </div>
            <div className="row sup" style={{ justifyContent: 'space-between' }}><span>{series[0]?.day}</span><span>today</span></div>
        </figure>
    );
}

export default function AdminUser() {
    const { person, workspaces, devices, web, series, days, defaultLimit } = usePage<Props>().props;
    const [limits, setLimits] = useState<Record<number, string>>(
        Object.fromEntries(workspaces.map((w) => [w.id, w.own_limit ? String(w.own_limit / 1e9) : ''])),
    );
    const save = (w: Ws, data: { limit_gb: string | null }) => router.post(`/admin/workspaces/${w.id}`, data, { preserveScroll: true });

    return (
        <AppLayout title={`${person.name} · Admin`}>
            <div>
                <Link href="/admin/users" className="sub">← All users</Link>
                <h1 className="h1" style={{ marginTop: 6 }}>{person.name}</h1>
                <p className="sub" style={{ margin: '4px 0 0' }}>
                    {person.email} · joined {person.joined} · last sign-in {ago(person.last_sign_in)}
                    {person.is_superadmin && <> · <span className="badge b-info">Superadmin</span></>}
                </p>
            </div>

            <section className="card card-pad" aria-labelledby="bw-h">
                <h2 id="bw-h" className="h2">Bandwidth, last {days} days</h2>
                <div className="form-grid">
                    <DayBars title="Downloaded" series={series} pick={(d) => d.down} />
                    <DayBars title="Uploaded" series={series} pick={(d) => d.up} />
                </div>
                <details>
                    <summary className="sub">Show as a table</summary>
                    <div className="tbl-wrap">
                        <table className="tbl">
                            <thead><tr><th className="th">Day</th><th className="th">Downloaded</th><th className="th">Uploaded</th></tr></thead>
                            <tbody>
                                {series.filter((d) => d.up || d.down).map((d) => (
                                    <tr key={d.day}><td className="td">{d.day}</td><td className="td mono">{bytes(d.down)}</td><td className="td mono">{bytes(d.up)}</td></tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                </details>
            </section>

            <section aria-labelledby="ws-h" className="stack">
                <h2 id="ws-h" className="h2">Workspaces</h2>
                <div className="card tbl-wrap">
                    <table className="tbl" style={{ minWidth: 860 }}>
                        <thead>
                            <tr><th className="th">Workspace</th><th className="th">Role</th><th className="th">Storage</th><th className="th">Used</th><th className="th">Files</th><th className="th">Bandwidth</th><th className="th">Limit</th></tr>
                        </thead>
                        <tbody>
                            {workspaces.map((w) => (
                                <tr key={w.id}>
                                    <td className="td">
                                        <span className="h3" style={{ display: 'block' }}>{w.name}</span>
                                        <span className="sup">{w.kind === 'organization' ? 'Organization' : 'Personal'}{w.owner && w.owner.id !== person.id ? ` · owner ${w.owner.email}` : ''}</span>
                                    </td>
                                    <td className="td">{w.role}</td>
                                    <td className="td">
                                        <span className={`badge ${w.ready ? 'b-ok' : 'b-warn'}`}>{DRIVER_LABEL[w.driver] ?? w.driver}{w.ready ? '' : ' · not set up'}</span>
                                        {w.folder && <span className="sup mono" style={{ display: 'block' }}>{w.folder}/</span>}
                                    </td>
                                    <td className="td"><UsageCell used={w.used} limit={w.limit} /></td>
                                    <td className="td mono">{w.files}</td>
                                    <td className="td mono">↓ {bytes(w.down)}<br />↑ {bytes(w.up)}</td>
                                    <td className="td">
                                        {w.driver === 'builtin' ? (
                                            <form className="row" style={{ gap: 6 }} onSubmit={(e) => { e.preventDefault(); save(w, { limit_gb: limits[w.id] || null }); }}>
                                                <input className="inp mono" style={{ width: 84, height: 32 }} inputMode="decimal" aria-label={`Limit in GB for ${w.name}`}
                                                    placeholder={String(defaultLimit / 1e9)} value={limits[w.id]} onChange={(e) => setLimits({ ...limits, [w.id]: e.target.value })} />
                                                <span className="sup">GB</span>
                                                <button type="submit" className="btn">Set</button>
                                            </form>
                                        ) : <span className="sup">none (own bucket)</span>}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="sup" style={{ margin: 0 }}>Leave the limit empty to use the default ({bytes(defaultLimit)}).</p>
            </section>

            <section aria-labelledby="dev-h" className="stack">
                <h2 id="dev-h" className="h2">Devices</h2>
                {devices.length === 0 ? (
                    <div className="card empty">No devices paired yet.</div>
                ) : (
                    <div className="card tbl-wrap">
                        <table className="tbl" style={{ minWidth: 760 }}>
                            <thead>
                                <tr><th className="th">Device</th><th className="th">Workspace</th><th className="th">Status</th><th className="th">Downloaded</th><th className="th">Uploaded</th><th className="th">Last seen</th><th className="th">App</th></tr>
                            </thead>
                            <tbody>
                                {devices.map((d) => (
                                    <tr key={d.id}>
                                        <td className="td"><span className="h3" style={{ display: 'block' }}>{d.name}</span><span className="sup">{d.os}{d.kind === 'mobile' ? ' · phone' : ''} · added {d.added}</span></td>
                                        <td className="td">{d.workspace ?? '—'}</td>
                                        <td className="td"><span className={`badge ${d.status === 'active' ? 'b-ok' : 'b-err'}`}>{d.status === 'active' ? 'Active' : 'Revoked'}</span></td>
                                        <td className="td mono">{bytes(d.down)}</td>
                                        <td className="td mono">{bytes(d.up)}</td>
                                        <td className="td sub">{ago(d.last_seen)}</td>
                                        <td className="td mono">{d.app_version ?? '—'}</td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <p className="sup" style={{ margin: 0 }}>From the web app (no device): ↓ {bytes(web.down)} · ↑ {bytes(web.up)} in the last {days} days.</p>
            </section>
        </AppLayout>
    );
}
