import { router, useForm, usePage } from '@inertiajs/react';
import Icon from '@/Components/Icon';
import AppLayout from '@/Layouts/AppLayout';
import { TRAVEL_BADGE, TRAVEL_LABEL, ago } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Member { id: number; name: string; email: string; role: 'owner' | 'admin' | 'member'; source: string; devices: number }
interface FolderRow { id: number; name: string; travel: string; travelExplicit: string | null; access: Record<string, string> }
interface Props extends SharedProps {
    members: Member[]; invites: { email: string; role: string; created_at: string }[]; folders: FolderRow[];
    canManage: boolean; isOwner: boolean; workspaceKind: string;
}

const ROLE_BADGE: Record<string, string> = { owner: 'b-info', admin: 'b-ok', member: 'b-mute' };

export default function People() {
    const { members, invites, folders, canManage } = usePage<Props>().props;
    const invite = useForm({ email: '', role: 'member' });
    const others = members.filter((m) => m.role === 'member');

    return (
        <AppLayout title="Users & access">
            <div className="head-row">
                <div>
                    <h1 className="h1">Users &amp; access</h1>
                    <p className="sub" style={{ margin: '4px 0 0' }}>You decide which folders each person sees, and how each folder may travel.</p>
                </div>
            </div>

            {canManage && (
                <form
                    className="card row"
                    style={{ padding: 12, gap: 8, flexWrap: 'wrap' }}
                    onSubmit={(e) => {
                        e.preventDefault();
                        invite.post('/people/invite', { onSuccess: () => invite.reset('email') });
                    }}
                >
                    <label htmlFor="inv-email" className="sub">Add someone</label>
                    <input id="inv-email" className="inp" type="email" required placeholder="name@example.com" value={invite.data.email} onChange={(e) => invite.setData('email', e.target.value)} style={{ flex: '1 1 220px' }} />
                    <select aria-label="Role" className="sel" style={{ height: 36 }} value={invite.data.role} onChange={(e) => invite.setData('role', e.target.value)}>
                        <option value="member">Member</option>
                        <option value="admin">Admin</option>
                    </select>
                    <button type="submit" className="btn btn-p" disabled={invite.processing}><Icon name="plus" size={16} />Add</button>
                    {invite.errors.email && <span className="err">{invite.errors.email}</span>}
                </form>
            )}

            <section className="stack" style={{ gap: 10 }}>
                <h2 className="h2">People</h2>
                <div className="card tbl-wrap">
                    <table className="tbl" style={{ minWidth: 640 }}>
                        <thead><tr><th className="th">Person</th><th className="th">Role</th><th className="th">Devices</th><th className="th">Account</th><th className="th" /></tr></thead>
                        <tbody>
                            {members.map((m) => (
                                <tr key={m.id}>
                                    <td className="td"><span className="h3" style={{ display: 'block' }}>{m.name}</span><span className="sup">{m.email}</span></td>
                                    <td className="td">
                                        {canManage && m.role !== 'owner' ? (
                                            <select aria-label={`Role for ${m.name}`} className="sel" value={m.role} onChange={(e) => router.post(`/people/${m.id}/role`, { role: e.target.value }, { preserveScroll: true })}>
                                                <option value="member">Member</option>
                                                <option value="admin">Admin</option>
                                            </select>
                                        ) : (
                                            <span className={`badge ${ROLE_BADGE[m.role]}`}>{m.role[0].toUpperCase() + m.role.slice(1)}</span>
                                        )}
                                    </td>
                                    <td className="td">{m.devices}</td>
                                    <td className="td sub">{m.source === 'clauth' ? 'Clauth' : 'Classets account'}</td>
                                    <td className="td" style={{ textAlign: 'right' }}>
                                        {canManage && m.role !== 'owner' && (
                                            <button type="button" className="btn btn-d" onClick={() => router.post(`/people/${m.id}/remove`, {}, { preserveScroll: true })}>Remove</button>
                                        )}
                                    </td>
                                </tr>
                            ))}
                            {invites.map((i) => (
                                <tr key={i.email}>
                                    <td className="td"><span className="h3" style={{ display: 'block' }}>{i.email}</span><span className="sup">Invited {ago(i.created_at)}</span></td>
                                    <td className="td"><span className="badge b-mute">{i.role}</span></td>
                                    <td className="td">—</td>
                                    <td className="td sub">Joins when they sign up</td>
                                    <td className="td" />
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
                <p className="sup" style={{ margin: 0 }}>
                    <strong style={{ color: 'var(--color-text-primary)' }}>Owner</strong> manages storage keys, people and every folder.{' '}
                    <strong style={{ color: 'var(--color-text-primary)' }}>Admin</strong> manages people, folders and devices.{' '}
                    <strong style={{ color: 'var(--color-text-primary)' }}>Member</strong> sees only folders shared with them. Removing someone revokes their devices.
                </p>
            </section>

            <section className="stack" style={{ gap: 10 }}>
                <h2 className="h2">Folder access</h2>
                {folders.length === 0 ? (
                    <div className="card empty">No folders yet.</div>
                ) : (
                    <div className="card tbl-wrap">
                        <table className="tbl" style={{ minWidth: 560 + others.length * 120 }}>
                            <thead>
                                <tr>
                                    <th className="th">Folder</th>
                                    {others.map((m) => <th key={m.id} className="th">{m.name}</th>)}
                                    <th className="th">How it travels</th>
                                </tr>
                            </thead>
                            <tbody>
                                {folders.map((f) => (
                                    <tr key={f.id}>
                                        <td className="td"><span className="row h3" style={{ gap: 8 }}><Icon name="folder" size={16} />{f.name}</span></td>
                                        {others.map((m) => (
                                            <td key={m.id} className="td">
                                                <select
                                                    aria-label={`${m.name} on ${f.name}`}
                                                    className="sel"
                                                    disabled={!canManage}
                                                    value={f.access[m.id] ?? 'inherit'}
                                                    onChange={(e) => router.post('/access', { folder_id: f.id, user_id: m.id, level: e.target.value }, { preserveScroll: true })}
                                                >
                                                    <option value="inherit">No access</option>
                                                    <option value="edit">Can edit</option>
                                                    <option value="view">View only</option>
                                                </select>
                                            </td>
                                        ))}
                                        <td className="td">
                                            {canManage ? (
                                                <select
                                                    aria-label={`How ${f.name} travels`}
                                                    className="sel"
                                                    value={f.travelExplicit ?? 'cloud_direct'}
                                                    onChange={(e) => router.post(`/folders/${f.id}/travel`, { travel: e.target.value }, { preserveScroll: true })}
                                                >
                                                    {Object.entries(TRAVEL_LABEL).map(([k, v]) => <option key={k} value={k}>{v}</option>)}
                                                </select>
                                            ) : (
                                                <span className={`badge ${TRAVEL_BADGE[f.travel]}`}>{TRAVEL_LABEL[f.travel]}</span>
                                            )}
                                        </td>
                                    </tr>
                                ))}
                            </tbody>
                        </table>
                    </div>
                )}
                <div style={{ display: 'grid', gridTemplateColumns: 'repeat(auto-fit, minmax(220px, 1fr))', gap: 12 }}>
                    {[
                        ['cloud_direct', 'Stored in your cloud storage and sent device to device when both are online.'],
                        ['direct_only', 'Never stored in the cloud. Moves only between devices.'],
                        ['web_only', 'In the cloud, browse and download on the web. Never copied to a device.'],
                        ['hidden', "Doesn't show up on any device. Devices that had it delete their copy on next sync."],
                    ].map(([k, text]) => (
                        <div key={k} className="card" style={{ padding: '14px 16px' }}>
                            <span className={`badge ${TRAVEL_BADGE[k]}`}>{TRAVEL_LABEL[k]}</span>
                            <p className="sup" style={{ margin: '8px 0 0', lineHeight: '18px' }}>{text}</p>
                        </div>
                    ))}
                </div>
            </section>
        </AppLayout>
    );
}
