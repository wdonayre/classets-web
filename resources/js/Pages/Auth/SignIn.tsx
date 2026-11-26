import { Head } from '@inertiajs/react';
import Mark from '@/Components/Mark';

/**
 * Sign-in screen from the mockup. The form is not wired yet: CLASSETS accounts and
 * "Continue with Clauth" arrive in Sprint 1.
 */
export default function SignIn() {
    return (
        <>
            <Head title="Sign in" />
            <div className="auth">
                <div className="auth-intro">
                    <div className="brand">
                        <Mark size={32} />
                        <span className="word">CLASSETS</span>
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

                        <button type="button" className="btn btn-lg" disabled>
                            Continue with Clauth
                        </button>
                        <p className="sup">For teams and companies that sign in through their organization.</p>

                        <div className="divider" aria-hidden="true">
                            <span />
                            <span className="sup">or with your CLASSETS account</span>
                            <span />
                        </div>

                        <form className="stack" onSubmit={(e) => e.preventDefault()}>
                            <label className="lbl" htmlFor="email">
                                Email
                                <input id="email" className="inp" type="email" autoComplete="email" />
                            </label>
                            <label className="lbl" htmlFor="password">
                                Password
                                <input id="password" className="inp" type="password" autoComplete="current-password" />
                            </label>
                            <button type="submit" className="btn btn-p btn-lg" disabled>
                                Sign in
                            </button>
                        </form>

                        <p className="sup">Sign-in opens in Sprint 1. This page only proves the web app runs.</p>
                    </section>
                </main>
            </div>
        </>
    );
}
