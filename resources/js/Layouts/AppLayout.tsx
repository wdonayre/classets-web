import { Head, Link, router, usePage } from '@inertiajs/react';
import { ReactNode, useEffect, useState } from 'react';
import Icon from '@/Components/Icon';
import Mark from '@/Components/Mark';
import type { SharedProps } from '@/types';

const NAV = [
    { href: '/files', label: 'Files', icon: 'folder', match: '/files' },
    { href: '/devices', label: 'Devices', icon: 'monitor', match: '/devices' },
    { href: '/people', label: 'Users & access', icon: 'users', match: '/people' },
    { href: '/activity', label: 'Activity', icon: 'activity', match: '/activity' },
    { href: '/trash', label: 'Trash', icon: 'trash', match: '/trash' },
    { href: '/settings', label: 'Settings', icon: 'settings', match: '/settings' },
];

const ADMIN_NAV = [
    { href: '/admin/users', label: 'Users', icon: 'users', match: '/admin/users' },
    { href: '/admin/organizations', label: 'Organizations', icon: 'server', match: '/admin/organizations' },
    { href: '/admin/storage', label: 'Global storage', icon: 'cloud', match: '/admin/storage' },
];

export default function AppLayout({ title, children, aside }: { title: string; children: ReactNode; aside?: ReactNode }) {
    const { auth, flash } = usePage<SharedProps>().props;
    const path = usePage().url;
    const [toast, setToast] = useState<{ kind: 'ok' | 'err'; text: string } | null>(null);

    useEffect(() => {
        if (flash?.success) setToast({ kind: 'ok', text: flash.success });
        else if (flash?.error) setToast({ kind: 'err', text: flash.error });
        const t = setTimeout(() => setToast(null), 5000);
        return () => clearTimeout(t);
    }, [flash?.success, flash?.error, path]);

    const initials = (auth?.user.name ?? '?').split(/\s+/).map((s) => s[0]).join('').slice(0, 2).toUpperCase();

    return (
        <>
            <Head title={title} />
            <div className="app" style={{ minHeight: '100vh' }}>
                <nav className="side" aria-label="Main">
                    <div className="brand">
                        <Mark />
                        <span className="word">Classets</span>
                    </div>
                    {NAV.map((n) => (
                        <Link key={n.href} href={n.href} className={`nav ${path.startsWith(n.match) ? 'on' : ''}`}>
                            <Icon name={n.icon} />
                            {n.label}
                        </Link>
                    ))}
                    {auth?.user.is_superadmin && (
                        <>
                            <span className="eyebrow side-group">Platform admin</span>
                            {ADMIN_NAV.map((n) => (
                                <Link key={n.href} href={n.href} className={`nav ${path.startsWith(n.match) ? 'on' : ''}`}>
                                    <Icon name={n.icon} />
                                    {n.label}
                                </Link>
                            ))}
                        </>
                    )}
                    {auth && auth.workspaces.length > 1 && (
                        <label className="lbl side-switch" htmlFor="ws-switch">
                            <span className="eyebrow">Workspace</span>
                            <select
                                id="ws-switch"
                                className="sel"
                                value={auth.workspace?.id}
                                onChange={(e) => router.post(`/workspace/${e.target.value}`)}
                            >
                                {auth.workspaces.map((w) => (
                                    <option key={w.id} value={w.id}>
                                        {w.name}
                                    </option>
                                ))}
                            </select>
                        </label>
                    )}
                </nav>

                <div className="main">
                    <div className="page">
                        <header className="top">
                            <span className="sub">{auth?.workspace?.name}</span>
                            <div className="row" style={{ marginLeft: 'auto' }}>
                                <span className="sup">{auth?.user.email}</span>
                                <div className="avatar" title={auth?.user.name}>
                                    {initials}
                                </div>
                                <button type="button" className="btn" onClick={() => router.post('/sign-out')}>
                                    <Icon name="out" size={16} />
                                    Sign out
                                </button>
                            </div>
                        </header>
                        <div className="page-body">
                            <main className="page-main">{children}</main>
                            {aside}
                        </div>
                    </div>
                </div>
            </div>
            {toast && (
                <div role="status" className={`toast ${toast.kind === 'ok' ? 'toast-ok' : 'toast-err'}`}>
                    <Icon name={toast.kind === 'ok' ? 'check' : 'x'} size={16} />
                    {toast.text}
                    <button type="button" aria-label="Dismiss" onClick={() => setToast(null)}>
                        <Icon name="x" size={14} />
                    </button>
                </div>
            )}
        </>
    );
}
