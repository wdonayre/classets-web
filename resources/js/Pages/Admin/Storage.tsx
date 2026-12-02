import { router, useForm, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import AdminTotals, { Totals } from '@/Components/AdminTotals';
import type { SharedProps } from '@/types';

interface Props extends SharedProps {
    settings: { account_id: string; bucket: string; access_key_id: string; has_secret: boolean; limit_gb: number; warn_percent: number };
    source: Record<string, 'here' | 'env' | null>;
    configured: boolean;
    tested: 'ok' | 'failed' | null;
    localFallback: boolean;
    totals: Totals;
}

const SRC = (s: 'here' | 'env' | null) => (s === 'env' ? <span className="sup"> · from the server's .env</span> : null);

export default function AdminStorage() {
    const { settings, source, configured, tested, localFallback, totals } = usePage<Props>().props;
    const badge = !configured
        ? { cls: 'b-warn', text: localFallback ? 'Using this server (testing)' : 'Not set up' }
        : tested === 'ok' ? { cls: 'b-ok', text: 'Connected' }
        : tested === 'failed' ? { cls: 'b-err', text: 'Test failed' }
        : { cls: 'b-warn', text: 'Not tested yet' };
    const f = useForm({ ...settings, secret_access_key: '' });

    return (
        <AppLayout title="Global storage · Admin">
            <div>
                <h1 className="h1">Global storage</h1>
                <p className="sub" style={{ margin: '4px 0 0' }}>The R2 bucket behind free built-in storage. Every personal account (and any organization that picks built-in) gets its own folder in it.</p>
            </div>
            <AdminTotals totals={totals} days={30} />

            <div className="form-grid">
                <section className="card card-pad" aria-labelledby="r2-h">
                    <div className="row">
                        <h2 id="r2-h" className="h2" style={{ flex: 1 }}>Global R2 storage</h2>
                        <span className={`badge ${badge.cls}`}>{badge.text}</span>
                    </div>
                    {!configured && (
                        <div className="notice notice-warn" role="status">
                            <span>Until this is set, personal accounts can't upload{localFallback ? ' (except here, where files go to this server for testing)' : ''}.</span>
                        </div>
                    )}
                    <form className="stack" onSubmit={(e) => { e.preventDefault(); f.post('/admin/storage', { preserveScroll: true, onSuccess: () => f.setData('secret_access_key', '') }); }}>
                        <label className="lbl" htmlFor="acc">
                            <span>Account ID{SRC(source.account_id)}</span>
                            <input id="acc" className="inp mono" value={f.data.account_id} onChange={(e) => f.setData('account_id', e.target.value)} autoComplete="off" />
                        </label>
                        {f.errors.account_id && <p className="err">{f.errors.account_id}</p>}
                        <label className="lbl" htmlFor="bucket">
                            <span>Bucket{SRC(source.bucket)}</span>
                            <input id="bucket" className="inp mono" value={f.data.bucket} onChange={(e) => f.setData('bucket', e.target.value)} autoComplete="off" />
                        </label>
                        {f.errors.bucket && <p className="err">{f.errors.bucket}</p>}
                        <label className="lbl" htmlFor="akid">
                            <span>Access key ID{SRC(source.access_key_id)}</span>
                            <input id="akid" className="inp mono" value={f.data.access_key_id} onChange={(e) => f.setData('access_key_id', e.target.value)} autoComplete="off" />
                        </label>
                        {f.errors.access_key_id && <p className="err">{f.errors.access_key_id}</p>}
                        <label className="lbl" htmlFor="secret">
                            <span>Secret access key{SRC(source.secret_access_key)}</span>
                            <input id="secret" className="inp mono" type="password" autoComplete="new-password"
                                placeholder={settings.has_secret ? 'Saved. Paste a new one to replace it.' : ''}
                                value={f.data.secret_access_key} onChange={(e) => f.setData('secret_access_key', e.target.value)} />
                            <span className="sup" style={{ fontWeight: 400, lineHeight: '18px' }}>Stored encrypted on this server. Never shown again, never sent to devices or browsers. Use a token limited to this bucket, and allow PUT and GET from this site in the bucket's CORS rules.</span>
                        </label>
                        {f.errors.secret_access_key && <p className="err">{f.errors.secret_access_key}</p>}

                        <h3 className="h3" style={{ margin: '6px 0 0' }}>Free storage per account</h3>
                        <div className="row" style={{ gap: 12, flexWrap: 'wrap' }}>
                            <label className="lbl" htmlFor="limit" style={{ flex: '1 1 140px' }}>
                                Limit (GB)
                                <input id="limit" className="inp mono" inputMode="decimal" value={f.data.limit_gb} onChange={(e) => f.setData('limit_gb', e.target.value as unknown as number)} />
                            </label>
                            <label className="lbl" htmlFor="warn" style={{ flex: '1 1 140px' }}>
                                Warn at (%)
                                <input id="warn" className="inp mono" inputMode="numeric" value={f.data.warn_percent} onChange={(e) => f.setData('warn_percent', e.target.value as unknown as number)} />
                            </label>
                        </div>
                        {(f.errors.limit_gb || f.errors.warn_percent) && <p className="err">{f.errors.limit_gb ?? f.errors.warn_percent}</p>}
                        <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>1 GB = 1,000,000,000 bytes. Older versions and trash count. You can give one account more on its page under Users.</p>

                        <div className="row" style={{ gap: 8, flexWrap: 'wrap' }}>
                            <button type="submit" className="btn btn-p" disabled={f.processing}>Save</button>
                            <button type="button" className="btn" disabled={!configured} onClick={() => router.post('/admin/storage/test', {}, { preserveScroll: true })}>Test connection</button>
                        </div>
                    </form>
                </section>

                <section className="card card-pad" aria-labelledby="lay-h">
                    <h2 id="lay-h" className="h2">Layout in the bucket</h2>
                    <dl className="kv">
                        <dt className="sub">Account folder</dt><dd className="mono">{f.data.bucket || 'classets'}/k3x9qa-william-donayre/</dd>
                        <dt className="sub">A file</dt><dd className="mono">…/k3x9qa-william-donayre/Photos/2026/beach.jpg</dd>
                        <dt className="sub">Older versions</dt><dd className="mono">…/.versions/</dd>
                        <dt className="sub">Deleted files</dt><dd className="mono">…/.trash/</dd>
                    </dl>
                    <p className="sup" style={{ margin: 0, lineHeight: '18px' }}>Folder names are set once and never renamed. Changing the bucket here doesn't move files already stored; only change it before accounts have uploaded.</p>
                </section>
            </div>
        </AppLayout>
    );
}
