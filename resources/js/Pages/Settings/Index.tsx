import { router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import Icon from '@/Components/Icon';
import { bytes } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Props extends SharedProps {
    workspace: { id: number; name: string; kind: string; clauth_org: string | null; clauth_domain: string | null; require_clauth: boolean };
    storage: { driver: 'local' | 'r2'; account_id: string; bucket: string; access_key_id: string; has_secret: boolean };
    localAllowed: boolean;
    r2GuideUrl: string;
    usage: { bytes: number; files: number; estimate_usd: number };
    isOwner: boolean;
}

export default function Settings() {
    const { workspace, storage, localAllowed, r2GuideUrl, usage, isOwner, clauthEnabled } = usePage<Props>().props;
    const r2Ready = storage.driver === 'r2' && storage.bucket !== '';
    const ws = useForm({ name: workspace.name, kind: workspace.kind, clauth_domain: workspace.clauth_domain ?? '', require_clauth: workspace.require_clauth });
    const st = useForm({ driver: localAllowed ? storage.driver : 'r2', account_id: storage.account_id, bucket: storage.bucket, access_key_id: storage.access_key_id, secret_access_key: '' });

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
                        <span className={`badge ${r2Ready ? 'b-ok' : 'b-mute'}`}>{r2Ready ? 'Cloudflare R2' : localAllowed ? 'Local (testing)' : 'Not set up'}</span>
                    </div>
                    <form
                        className="stack"
                        onSubmit={(e) => {
                            e.preventDefault();
                            st.post('/settings/storage', { preserveScroll: true, onSuccess: () => st.setData('secret_access_key', '') });
                        }}
                    >
                        <fieldset disabled={!isOwner} style={{ border: 0, padding: 0, margin: 0, display: 'flex', flexDirection: 'column', gap: 12 }}>
                            {localAllowed ? (
                                <div className="seg" role="group" aria-label="Storage driver">
                                    <button type="button" className={st.data.driver === 'local' ? 'on' : ''} onClick={() => st.setData('driver', 'local')}>Local on this server</button>
                                    <button type="button" className={st.data.driver === 'r2' ? 'on' : ''} onClick={() => st.setData('driver', 'r2')}>Cloudflare R2</button>
                                </div>
                            ) : (
                                !r2Ready && <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>Files live in your own Cloudflare R2 bucket. Connect one to start uploading; until then nobody in this workspace can add files.</p>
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
                            {st.data.driver === 'local' ? (
                                <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>Files are kept on this server and handed out through the same expiring one-file links R2 would use. Good for testing; switch to R2 for real use.</p>
                            ) : (
                                <>
                                    <label className="lbl" htmlFor="acc">Account ID<input id="acc" className="inp mono" value={st.data.account_id} onChange={(e) => st.setData('account_id', e.target.value)} /></label>
                                    <label className="lbl" htmlFor="bucket">Bucket<input id="bucket" className="inp mono" value={st.data.bucket} onChange={(e) => st.setData('bucket', e.target.value)} /></label>
                                    <label className="lbl" htmlFor="akid">Access key ID<input id="akid" className="inp mono" value={st.data.access_key_id} onChange={(e) => st.setData('access_key_id', e.target.value)} autoComplete="off" /></label>
                                    <label className="lbl" htmlFor="secret">
                                        Secret access key
                                        <input id="secret" className="inp mono" type="password" autoComplete="new-password" placeholder={storage.has_secret ? 'Saved. Paste a new one to replace it.' : ''} value={st.data.secret_access_key} onChange={(e) => st.setData('secret_access_key', e.target.value)} />
                                        <span className="sup" style={{ fontWeight: 400, lineHeight: '18px' }}>Stored encrypted on this server. Never shown again, never sent to devices or browsers. Use a token limited to this one bucket, and add a CORS rule allowing PUT and GET from this site for browser uploads.</span>
                                    </label>
                                </>
                            )}
                            <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
                                <button type="submit" className="btn btn-p" disabled={st.processing}>Save storage</button>
                                <button type="button" className="btn" onClick={() => router.post('/settings/storage/test', {}, { preserveScroll: true })}>Test connection</button>
                            </div>
                        </fieldset>
                    </form>
                </section>

                <section className="card card-pad" aria-labelledby="ws-h">
                    <div className="row">
                        <h2 id="ws-h" className="h2" style={{ flex: 1 }}>Workspace &amp; sign-in</h2>
                        <span className={`badge ${clauthEnabled ? 'b-info' : 'b-mute'}`}>{clauthEnabled ? 'Clauth available' : 'Clauth not set up'}</span>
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
                            <div className="seg" role="group" aria-label="Workspace kind">
                                <button type="button" className={ws.data.kind === 'personal' ? 'on' : ''} onClick={() => ws.setData('kind', 'personal')}>Personal</button>
                                <button type="button" className={ws.data.kind === 'organization' ? 'on' : ''} onClick={() => ws.setData('kind', 'organization')}>Organization</button>
                            </div>
                            {ws.data.kind === 'organization' && (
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
                    <h2 id="use-h" className="h2">Usage</h2>
                    <div style={{ display: 'grid', gridTemplateColumns: 'repeat(3, minmax(0, 1fr))', gap: 12 }}>
                        <div><div className="eyebrow">Stored</div><div className="mono" style={{ fontSize: 22, fontWeight: 600, marginTop: 4 }}>{bytes(usage.bytes)}</div></div>
                        <div><div className="eyebrow">Unique files</div><div className="mono" style={{ fontSize: 22, fontWeight: 600, marginTop: 4 }}>{usage.files}</div></div>
                        <div><div className="eyebrow">Est. R2 cost</div><div className="mono" style={{ fontSize: 22, fontWeight: 600, marginTop: 4 }}>${usage.estimate_usd.toFixed(2)}/mo</div></div>
                    </div>
                    <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>Estimate from R2 list prices: first 10 GB free, then $0.015 per GB-month; downloads have no traffic fee. Check your Cloudflare bill for the real figure.</p>
                </section>
            </div>
        </AppLayout>
    );
}
