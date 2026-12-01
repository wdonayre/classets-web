import { bytes } from '@/lib/format';

export interface Totals {
    users: number; workspaces: number; organizations: number; devices: number;
    builtin_used: number; own_used: number; up: number; down: number; bucket: string | null;
}

/** Platform totals at the top of every admin page. */
export default function AdminTotals({ totals, days }: { totals: Totals; days: number }) {
    const tiles = [
        { label: 'Accounts', value: String(totals.users), note: `${totals.organizations} organization${totals.organizations === 1 ? '' : 's'} · ${totals.workspaces} workspaces` },
        { label: 'Free storage used', value: bytes(totals.builtin_used), note: totals.bucket ? `bucket ${totals.bucket}` : 'platform bucket not set' },
        { label: 'Own buckets', value: bytes(totals.own_used), note: 'organizations' },
        { label: `Downloads, ${days} days`, value: bytes(totals.down), note: `uploads ${bytes(totals.up)}` },
        { label: 'Active devices', value: String(totals.devices), note: 'paired, not revoked' },
    ];
    return (
        <div className="stat-grid">
            {tiles.map((t) => (
                <div key={t.label} className="card stat">
                    <span className="sub">{t.label}</span>
                    <span className="stat-v">{t.value}</span>
                    <span className="sup">{t.note}</span>
                </div>
            ))}
        </div>
    );
}

export function UsageCell({ used, limit }: { used: number; limit: number | null }) {
    if (!limit) return <span className="mono">{bytes(used)}</span>;
    const pct = Math.min(100, (used / limit) * 100);
    return (
        <span className="usage-cell">
            <span className="mono">{bytes(used)} <span className="sup">of {bytes(limit)}</span></span>
            <span className={`bar ${pct >= 100 ? 'err' : pct >= 80 ? 'warn' : ''}`} role="img" aria-label={`${Math.round(pct)}% used`}><span style={{ width: `${pct}%` }} /></span>
        </span>
    );
}

export const DRIVER_LABEL: Record<string, string> = { builtin: 'Free (built-in)', r2: 'Own R2', local: 'This server' };
