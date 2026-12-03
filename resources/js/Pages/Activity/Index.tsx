import { usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { when } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Props extends SharedProps {
    rows: { id: number; action: string; subject: string | null; meta: Record<string, unknown> | null; user: string | null; device: string | null; ip: string | null; at: string }[];
}

const LABEL: Record<string, string> = {
    'account.created': 'Created the account',
    'file.uploaded': 'Uploaded on the web',
    'file.uploaded_from_device': 'Uploaded from a device',
    'file.moved_directly': 'Moved device to device',
    'file.downloaded': 'Downloaded',
    'file.trashed': 'Moved to Trash',
    'file.restored': 'Restored from Trash',
    'file.version_restored': 'Restored an old version',
    'folder.created': 'Created a folder',
    'folder.travel_changed': 'Changed how a folder travels',
    'folder.access_changed': 'Changed folder access',
    'device.requested': 'Asked to add a device',
    'device.approved': 'Approved a device',
    'device.approved_from_phone': 'Approved a device from a phone',
    'device.denied': 'Denied a device',
    'device.revoked': 'Revoked a device',
    'device.rule_changed': 'Changed a device sync rule',
    'member.added': 'Added a person',
    'member.invited': 'Invited a person',
    'member.joined': 'Joined the workspace',
    'member.role_changed': 'Changed a role',
    'member.removed': 'Removed a person',
    'storage.updated': 'Changed storage settings',
    'storage.tested': 'Tested storage',
    'workspace.updated': 'Changed workspace settings',
};

export default function Activity() {
    const { rows } = usePage<Props>().props;

    return (
        <AppLayout title="Activity">
            <div>
                <h1 className="h1">Activity</h1>
                <p className="sub" style={{ margin: '4px 0 0' }}>Who did what, from which device. The last 300 events.</p>
            </div>
            {rows.length === 0 ? (
                <div className="card empty">Nothing yet.</div>
            ) : (
                <div className="card tbl-wrap">
                    <table className="tbl" style={{ minWidth: 720 }}>
                        <thead><tr><th className="th">When</th><th className="th">Who</th><th className="th">What</th><th className="th">On</th></tr></thead>
                        <tbody>
                            {rows.map((r) => (
                                <tr key={r.id}>
                                    <td className="td sub" style={{ whiteSpace: 'nowrap' }}>{when(r.at)}</td>
                                    <td className="td">{r.user ?? '—'}{r.device && <span className="sup" style={{ display: 'block' }}>via {r.device}</span>}</td>
                                    <td className="td">{LABEL[r.action] ?? r.action}</td>
                                    <td className="td sub" style={{ wordBreak: 'break-word' }}>{r.subject}</td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppLayout>
    );
}
