import { Head, Link, useForm, usePage } from '@inertiajs/react';
import Icon from '@/Components/Icon';
import Mark from '@/Components/Mark';
import type { SharedProps } from '@/types';

export default function SignIn() {
    const { clauthEnabled } = usePage<SharedProps>().props;
    const form = useForm({ email: '', password: '', remember: true });

    return (
        <>
            <Head title="Sign in" />
            <div className="auth">
                <div className="auth-intro">
                    <div className="brand">
                        <Mark size={32} />
                        <span className="word">Classets</span>
                    </div>
                    <h1 className="display">Your files, on every device you trust.</h1>
                    <ul className="sub auth-points">
                        <li>Sync to your own cloud storage, or straight between your devices.</li>
                        <li>Every device is approved by a person before it gets a single file.</li>
                        <li>Teams sign in through their organization with Clauth.</li>
                    </ul>
                </div>

                <main className="auth-main">
                    <section className="auth-card" aria-labelledby="signin-title">
                        <h2 id="signin-title" className="h1">Sign in</h2>

                        <button type="button" className="btn btn-lg" disabled={!clauthEnabled} title={clauthEnabled ? '' : 'Clauth is not set up on this server yet'}>
                            <Icon name="key" />
                            Continue with Clauth
                        </button>
                        <p className="sup">
                            {clauthEnabled ? 'For teams and companies that sign in through their organization.' : 'Clauth sign-in is not set up on this server yet.'}
                        </p>

                        <div className="divider" aria-hidden="true">
                            <span />
                            <span className="sup">or with your Classets account</span>
                            <span />
                        </div>

                        <form
                            className="stack"
                            onSubmit={(e) => {
                                e.preventDefault();
                                form.post('/sign-in', { onFinish: () => form.reset('password') });
                            }}
                        >
                            <label className="lbl" htmlFor="email">
                                Email
                                <input id="email" className="inp" type="email" autoComplete="email" required value={form.data.email} onChange={(e) => form.setData('email', e.target.value)} />
                            </label>
                            {form.errors.email && <p className="err">{form.errors.email}</p>}
                            <label className="lbl" htmlFor="password">
                                Password
                                <input id="password" className="inp" type="password" autoComplete="current-password" required value={form.data.password} onChange={(e) => form.setData('password', e.target.value)} />
                            </label>
                            <label className="row" htmlFor="remember" style={{ gap: 8 }}>
                                <input id="remember" type="checkbox" checked={form.data.remember} onChange={(e) => form.setData('remember', e.target.checked)} />
                                Keep me signed in on this browser
                            </label>
                            <button type="submit" className="btn btn-p btn-lg" disabled={form.processing}>
                                {form.processing ? 'Signing in…' : 'Sign in'}
                            </button>
                        </form>

                        <p className="sub" style={{ textAlign: 'center', margin: 0 }}>
                            New here? <Link href="/sign-up" style={{ fontWeight: 600 }}>Create an account</Link>
                        </p>
                    </section>
                </main>
            </div>
        </>
    );
}
