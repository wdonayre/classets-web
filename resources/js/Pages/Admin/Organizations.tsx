import { Link, router, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import AdminTotals, { DRIVER_LABEL, Totals, UsageCell } from '@/Components/AdminTotals';
import { bytes } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Ws {
    id: number; name: string; kind: string; driver: string; ready: boolean; folder: string | null;
    used: number; limit: number | null; people: number; devices: number; files: number; up: number; down: number; created: string;
    owner: { id: number; name: string; email: string } | null;
}
interface Props extends SharedProps { workspaces: Ws[]; totals: Totals; days: number; defaultLimit: number }

export default function AdminOrganizations() {
    const { workspaces, totals, days } = usePage<Props>().props;
    const [q, setQ] = useState('');
    const [kind, setKind] = useState<'all' | 'personal' | 'organization'>('organization');
    const [driver, setDriver] = useState('all');
    const rows = useMemo(() => {
        const s = q.trim().toLowerCase();
        return workspaces
            .filter((w) => (kind === 'all' || w.kind === kind) && (driver === 'all' || w.driver === driver)
                && (!s || w.name.toLowerCase().includes(s) || (w.owner?.email ?? '').toLowerCase().includes(s)))
            .sort((a, b) => b.used - a.used);
    }, [workspaces, q, kind, driver]);
    const setKindOf = (w: Ws, k: string) => {
        if (confirm(k === 'organization'
            ? `Make "${w.name}" an organization? Its owner can then connect their own R2 bucket.`
            : `Make "${w.name}" personal? It will use free built-in storage only.`)) {
            router.post(`/admin/workspaces/${w.id}`, { kind: k }, { preserveScroll: true });
        }
    };

    return (
        <AppLayout title="Organizations · Admin">
            <div>
                <h1 className="h1">Organizations</h1>
                <p className="sub" style={{ margin: '4px 0 0' }}>Every workspace, largest first. Organizations may use their own R2 bucket; personal workspaces always use free built-in storage.</p>
            </div>
            <AdminTotals totals={totals} days={days} />

            <div className="filters">
                <input className="inp" type="search" placeholder="Search name or owner email" aria-label="Search workspaces" value={q} onChange={(e) => setQ(e.target.value)} style={{ flex: '1 1 240px' }} />
                <div className="seg" role="group" aria-label="Workspace type">
                    {(['organization', 'personal', 'all'] as const).map((k) => (
                        <button key={k} type="button" className={kind === k ? 'on' : ''} aria-pressed={kind === k} onClick={() => setKind(k)}>
                            {k === 'all' ? 'All' : k === 'personal' ? 'Personal' : 'Organizations'}
                        </button>
                    ))}
                </div>
                <div className="seg" role="group" aria-label="Storage">
                    {['all', 'builtin', 'r2'].map((d) => (
                        <button key={d} type="button" className={driver === d ? 'on' : ''} aria-pressed={driver === d} onClick={() => setDriver(d)}>
                            {d === 'all' ? 'Any storage' : DRIVER_LABEL[d]}
                        </button>
                    ))}
                </div>
            </div>

            {rows.length === 0 ? (
                <div className="card empty">No workspaces match.</div>
            ) : (
                <div className="card tbl-wrap">
                    <table className="tbl" style={{ minWidth: 900 }}>
                        <thead>
                            <tr>
                                <th className="th">Workspace</th><th className="th">Owner</th><th className="th">Storage</th><th className="th">Used</th>
                                <th className="th">People</th><th className="th">Devices</th><th className="th">Bandwidth, {days} d</th><th className="th">Type</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((w) => (
                                <tr key={w.id}>
                                    <td className="td"><span className="h3" style={{ display: 'block' }}>{w.name}</span><span className="sup">{w.files} files · since {w.created}</span></td>
                                    <td className="td">{w.owner ? <Link href={`/admin/users/${w.owner.id}`} className="person-link"><span>{w.owner.name}</span><span className="sup">{w.owner.email}</span></Link> : '—'}</td>
                                    <td className="td">
                                        <span className={`badge ${w.ready ? 'b-ok' : 'b-warn'}`}>{DRIVER_LABEL[w.driver] ?? w.driver}{w.ready ? '' : ' · not set up'}</span>
                                        {w.folder && <span className="sup mono" style={{ display: 'block' }}>{w.folder}/</span>}
                                    </td>
                                    <td className="td"><UsageCell used={w.used} limit={w.limit} /></td>
                                    <td className="td mono">{w.people}</td>
                                    <td className="td mono">{w.devices}</td>
                                    <td className="td mono">↓ {bytes(w.down)}<br />↑ {bytes(w.up)}</td>
                                    <td className="td">
                                        <select className="sel" aria-label={`Type of ${w.name}`} value={w.kind} onChange={(e) => setKindOf(w, e.target.value)}>
                                            <option value="personal">Personal</option>
                                            <option value="organization">Organization</option>
                                        </select>
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppLayout>
    );
}
