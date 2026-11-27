import { Head, Link, useForm, usePage } from '@inertiajs/react';
import Icon from '@/Components/Icon';
import Mark from '@/Components/Mark';
import type { SharedProps } from '@/types';

function strength(p: string): { label: string; pct: number; ok: boolean } {
    const score = Math.min(4, Math.floor(p.length / 4) + (/[^a-z]/i.test(p) ? 1 : 0));
    const ok = p.length >= 10;
    return { label: ok ? (score >= 4 ? 'Strong' : 'Good') : 'At least 10 characters', pct: Math.min(100, p.length * 7), ok };
}

export default function SignUp() {
    const { clauthEnabled } = usePage<SharedProps>().props;
    const form = useForm({ name: '', email: '', password: '', terms: false });
    const s = strength(form.data.password);

    return (
        <>
            <Head title="Create an account" />
            <div className="auth" style={{ flexDirection: 'column', alignItems: 'center', gap: 28, padding: '40px 16px' }}>
                <header className="brand" style={{ padding: 0 }}>
                    <Mark size={32} />
                    <span className="word">Classets</span>
                </header>
                <div style={{ textAlign: 'center', maxWidth: 620 }}>
                    <h1 className="h1" style={{ fontSize: 30, lineHeight: '38px' }}>Create your account</h1>
                    <p className="sub" style={{ margin: '6px 0 0' }}>Pick how you'll use Classets. You can join a company workspace later with the same email.</p>
                </div>

                <div className="form-grid" style={{ width: '100%', maxWidth: 980 }}>
                    <section className="auth-card" style={{ maxWidth: 'none', outline: '2px solid var(--color-accent)', outlineOffset: -2 }} aria-labelledby="personal">
                        <div className="row" style={{ justifyContent: 'space-between' }}>
                            <h2 id="personal" className="h2">Just me</h2>
                            <span className="badge b-mute">Classets account</span>
                        </div>
                        <p className="sub" style={{ margin: 0 }}>Your own workspace. Sign in with email and password.</p>
                        <form
                            className="stack"
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.post('/sign-up');
                            }}
                        >
                            <label className="lbl" htmlFor="name">
                                Your name
                                <input id="name" className="inp" autoComplete="name" required value={form.data.name} onChange={(e) => form.setData('name', e.target.value)} />
                            </label>
                            {form.errors.name && <p className="err">{form.errors.name}</p>}
                            <label className="lbl" htmlFor="email">
                                Email
                                <input id="email" className="inp" type="email" autoComplete="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />
                            </label>
                            {form.errors.email && <p className="err">{form.errors.email}</p>}
                            <label className="lbl" htmlFor="password">
                                Password
                                <input id="password" className="inp" type="password" autoComplete="new-password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />
                            </label>
                            <div className="row" style={{ gap: 8 }}>
                                <span className="bar" style={{ flex: 1 }}>
                                    <span style={{ width: `${s.pct}%`, background: s.ok ? 'var(--color-success)' : 'var(--color-warning)' }} />
                                </span>
                                <span className="sup">{s.label}</span>
                            </div>
                            {form.errors.password && <p className="err">{form.errors.password}</p>}
                            <label className="row" htmlFor="terms" style={{ gap: 8, alignItems: 'flex-start' }}>
                                <input id="terms" type="checkbox" checked={form.data.terms} onChange={(e) => form.setData('terms', e.target.checked)} style={{ marginTop: 3 }} />
                                <span>I agree to the terms and privacy policy</span>
                            </label>
                            {form.errors.terms && <p className="err">Please accept the terms to continue.</p>}
                            <button type="submit" className="btn btn-p btn-lg" disabled={form.processing}>
                                {form.processing ? 'Creating…' : 'Create account'}
                            </button>
                        </form>
                    </section>

                    <section className="auth-card" style={{ maxWidth: 'none' }} aria-labelledby="org">
                        <div className="row" style={{ justifyContent: 'space-between' }}>
                            <h2 id="org" className="h2">My organization</h2>
                            <span className="badge b-info">Clauth</span>
                        </div>
                        <p className="sub" style={{ margin: 0 }}>A shared workspace for a company or team. Your organization's Clauth handles sign-in, people and roles.</p>
                        <ul className="sub" style={{ margin: 0, paddingLeft: 18, lineHeight: '24px' }}>
                            <li>People sign in with Clauth, with your org's 2-step and passkey rules.</li>
                            <li>Owners, admins and members come from Clauth roles.</li>
                            <li>Remove someone in Clauth and their access and devices are cut off.</li>
                            <li>Require Clauth for your company email domain.</li>
                        </ul>
                        <button type="button" className="btn btn-lg" disabled={!clauthEnabled}>
                            <Icon name="key" />
                            Set up with Clauth
                        </button>
                        <p className="sup">
                            {clauthEnabled
                                ? 'An owner or admin of the Clauth organization connects it once.'
                                : 'Clauth is not connected on this server yet. Create a Classets account now and switch the workspace to an organization in Settings later.'}
                        </p>
                    </section>
                </div>

                <p className="sub" style={{ margin: 0 }}>
                    Already have an account? <Link href="/sign-in" style={{ fontWeight: 600 }}>Sign in</Link>
                </p>
            </div>
        </>
    );
}
