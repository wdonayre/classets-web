import { router, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AppLayout from '@/Layouts/AppLayout';
import { when } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Props extends SharedProps {
    code: string;
    pairing: { user_code: string; name: string; os: string; kind: string; app_version: string | null; status: string; requested_at: string; expires_at: string; ip: string | null } | null;
    invalid: boolean;
    canApprove: boolean;
    folders: { id: number; name: string; path: string }[];
}

const OS: Record<string, string> = { windows: 'Windows', macos: 'macOS', linux: 'Linux', ios: 'iPhone / iPad', android: 'Android' };

export default function Approve() {
    const { code, pairing, invalid, canApprove, folders } = usePage<Props>().props;
    const [typed, setTyped] = useState(code);
    const [chosen, setChosen] = useState<number[]>(folders.map((f) => f.id));
    const [busy, setBusy] = useState(false);

    const decide = (action: 'approve' | 'deny' | 'request') => {
        setBusy(true);
        router.post('/approve', { code: pairing!.user_code, action, folder_ids: chosen }, { onFinish: () => setBusy(false) });
    };

    return (
        <AppLayout title="Approve a device">
            <div style={{ maxWidth: 560, display: 'flex', flexDirection: 'column', gap: 20 }}>
                <div>
                    <div className="eyebrow">New device</div>
                    <h1 className="h1" style={{ marginTop: 4 }}>{pairing ? pairing.name : 'Approve a device'}</h1>
                    <p className="sub" style={{ margin: '6px 0 0' }}>
                        The app on the device shows a code. Only approve if you can see that same code on the device in front of you.
                    </p>
                </div>

                <form
                    className="row"
                    style={{ gap: 8, flexWrap: 'wrap' }}
                    onSubmit={(e) => {
                        e.preventDefault();
                        router.get('/approve', { code: typed });
                    }}
                >
                    <label className="lbl" htmlFor="code" style={{ flex: '1 1 220px' }}>
                        Code on the device
                        <input id="code" className="inp mono" style={{ fontSize: 20, letterSpacing: '.12em', height: 48 }} value={typed} onChange={(e) => setTyped(e.target.value.toUpperCase())} placeholder="KQ7M-4TZP" autoComplete="off" />
                    </label>
                    <button type="submit" className="btn btn-lg" style={{ alignSelf: 'flex-end' }}>Check code</button>
                </form>
                {invalid && <p className="err" style={{ margin: 0 }}>That code has expired or was already used. Start sign-in again on the device.</p>}

                {pairing && (
                    <section className="card card-pad" aria-label="Device details">
                        <dl className="well" style={{ margin: 0, display: 'grid', gridTemplateColumns: 'repeat(2, minmax(0, 1fr))', gap: '12px 16px', padding: '14px 16px' }}>
                            <div><dt className="sup">Device</dt><dd className="h3" style={{ margin: 0 }}>{pairing.name}</dd></div>
                            <div><dt className="sup">System</dt><dd style={{ margin: 0 }}>{OS[pairing.os] ?? pairing.os}{pairing.app_version ? ` · app ${pairing.app_version}` : ''}</dd></div>
                            <div><dt className="sup">Requested</dt><dd style={{ margin: 0 }}>{when(pairing.requested_at)}</dd></div>
                            <div><dt className="sup">From address</dt><dd className="mono" style={{ margin: 0 }}>{pairing.ip ?? '—'}</dd></div>
                        </dl>

                        {canApprove && pairing.kind !== 'mobile' && folders.length > 0 && (
                            <fieldset style={{ border: 0, padding: 0, margin: 0, display: 'flex', flexDirection: 'column', gap: 8 }}>
                                <legend className="h3" style={{ marginBottom: 8, fontWeight: 500 }}>Start with these folders</legend>
                                {folders.map((f) => (
                                    <label key={f.id} className="row" style={{ gap: 8 }} htmlFor={`f${f.id}`}>
                                        <input
                                            id={`f${f.id}`}
                                            type="checkbox"
                                            checked={chosen.includes(f.id)}
                                            onChange={(e) => setChosen((c) => (e.target.checked ? [...c, f.id] : c.filter((x) => x !== f.id)))}
                                        />
                                        {f.name}
                                    </label>
                                ))}
                            </fieldset>
                        )}

                        {canApprove ? (
                            <div className="row" style={{ gap: 10, flexWrap: 'wrap' }}>
                                <button type="button" className="btn btn-p btn-lg" style={{ flex: '1 1 160px' }} disabled={busy} onClick={() => decide('approve')}>Approve device</button>
                                <button type="button" className="btn btn-lg" style={{ flex: '1 1 120px' }} disabled={busy} onClick={() => decide('deny')}>Deny</button>
                            </div>
                        ) : (
                            <>
                                <p className="sub" style={{ margin: 0 }}>Only an owner or admin can approve devices here. Send it to them for approval.</p>
                                <div className="row" style={{ gap: 10, flexWrap: 'wrap' }}>
                                    <button type="button" className="btn btn-p btn-lg" style={{ flex: '1 1 160px' }} disabled={busy} onClick={() => decide('request')}>Ask an admin to approve</button>
                                    <button type="button" className="btn btn-lg" disabled={busy} onClick={() => decide('deny')}>This isn't my device</button>
                                </div>
                            </>
                        )}
                    </section>
                )}
            </div>
        </AppLayout>
    );
}
