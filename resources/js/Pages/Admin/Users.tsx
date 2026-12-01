import { Link, usePage } from '@inertiajs/react';
import { useMemo, useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import AdminTotals, { Totals, UsageCell } from '@/Components/AdminTotals';
import { ago, bytes } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Row {
    id: number; name: string; email: string; is_superadmin: boolean; kind: string; workspaces: number;
    used: number; used_builtin: number; limit: number | null; up: number; down: number;
    devices: number; devices_total: number; last_seen: string | null; joined: string;
}
interface Props extends SharedProps { users: Row[]; totals: Totals; days: number }

const SORTS: Record<string, { label: string; key: (r: Row) => number | string }> = {
    used: { label: 'Storage', key: (r) => r.used },
    down: { label: 'Bandwidth', key: (r) => r.down + r.up },
    devices: { label: 'Devices', key: (r) => r.devices },
    last_seen: { label: 'Last seen', key: (r) => r.last_seen ?? '' },
    joined: { label: 'Joined', key: (r) => r.joined },
};

export default function AdminUsers() {
    const { users, totals, days } = usePage<Props>().props;
    const [q, setQ] = useState('');
    const [kind, setKind] = useState<'all' | 'personal' | 'organization'>('all');
    const [sort, setSort] = useState('used');
    const rows = useMemo(() => {
        const s = q.trim().toLowerCase();
        return users
            .filter((u) => (kind === 'all' || u.kind === kind) && (!s || u.name.toLowerCase().includes(s) || u.email.toLowerCase().includes(s)))
            .sort((a, b) => {
                const x = SORTS[sort].key(a), y = SORTS[sort].key(b);
                return x < y ? 1 : x > y ? -1 : 0;
            });
    }, [users, q, kind, sort]);

    return (
        <AppLayout title="Users · Admin">
            <div>
                <h1 className="h1">Users</h1>
                <p className="sub" style={{ margin: '4px 0 0' }}>Every account on Classets: storage, bandwidth over the last {days} days and devices. Sizes only, never file names.</p>
            </div>
            <AdminTotals totals={totals} days={days} />

            <div className="filters">
                <input className="inp" type="search" placeholder="Search name or email" aria-label="Search users" value={q} onChange={(e) => setQ(e.target.value)} style={{ flex: '1 1 240px' }} />
                <div className="seg" role="group" aria-label="Account type">
                    {(['all', 'personal', 'organization'] as const).map((k) => (
                        <button key={k} type="button" className={kind === k ? 'on' : ''} aria-pressed={kind === k} onClick={() => setKind(k)}>
                            {k === 'all' ? 'All' : k === 'personal' ? 'Personal' : 'Organizations'}
                        </button>
                    ))}
                </div>
                <label className="row sub" style={{ gap: 6 }}>
                    Sort by
                    <select className="sel" value={sort} onChange={(e) => setSort(e.target.value)}>
                        {Object.entries(SORTS).map(([k, v]) => <option key={k} value={k}>{v.label}</option>)}
                    </select>
                </label>
            </div>

            {rows.length === 0 ? (
                <div className="card empty">No accounts match.</div>
            ) : (
                <div className="card tbl-wrap">
                    <table className="tbl" style={{ minWidth: 860 }}>
                        <thead>
                            <tr>
                                <th className="th">Person</th><th className="th">Type</th><th className="th">Storage</th>
                                <th className="th">Downloaded</th><th className="th">Uploaded</th><th className="th">Devices</th>
                                <th className="th">Last seen</th><th className="th">Joined</th>
                            </tr>
                        </thead>
                        <tbody>
                            {rows.map((u) => (
                                <tr key={u.id}>
                                    <td className="td">
                                        <Link href={`/admin/users/${u.id}`} className="person-link">
                                            <span className="h3">{u.name}</span>
                                            <span className="sup">{u.email}</span>
                                        </Link>
                                        {u.is_superadmin && <span className="badge b-info" style={{ marginTop: 4 }}>Superadmin</span>}
                                    </td>
                                    <td className="td">
                                        <span className={`badge ${u.kind === 'organization' ? 'b-info' : 'b-mute'}`}>{u.kind === 'organization' ? 'Organization' : 'Personal'}</span>
                                        {u.workspaces > 1 && <span className="sup" style={{ display: 'block' }}>in {u.workspaces} workspaces</span>}
                                    </td>
                                    <td className="td"><UsageCell used={u.used} limit={u.limit} /></td>
                                    <td className="td mono">{bytes(u.down)}</td>
                                    <td className="td mono">{bytes(u.up)}</td>
                                    <td className="td mono">{u.devices}{u.devices_total > u.devices && <span className="sup"> (+{u.devices_total - u.devices} revoked)</span>}</td>
                                    <td className="td sub">{ago(u.last_seen)}</td>
                                    <td className="td sub">{u.joined}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
            <p className="sup" style={{ margin: 0 }}>Storage counts the workspaces each person owns. Bandwidth is what Classets handed out links for (downloads and committed uploads), from its own records.</p>
        </AppLayout>
    );
}
