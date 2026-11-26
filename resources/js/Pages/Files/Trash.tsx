import { router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { bytes, when } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Props extends SharedProps {
    files: { id: number; name: string; path: string; size: number | null; trashed_at: string; canEdit: boolean }[];
}

export default function Trash() {
    const { files } = usePage<Props>().props;

    return (
        <AppLayout title="Trash">
            <div>
                <h1 className="h1">Trash</h1>
                <p className="sub" style={{ margin: '4px 0 0' }}>Files deleted here or on a device. Restore puts them back everywhere they sync.</p>
            </div>
            {files.length === 0 ? (
                <div className="card empty">Trash is empty.</div>
            ) : (
                <div className="card tbl-wrap">
                    <table className="tbl" style={{ minWidth: 640 }}>
                        <thead>
                            <tr><th className="th">File</th><th className="th">Size</th><th className="th">Deleted</th><th className="th" /></tr>
                        </thead>
                        <tbody>
                            {files.map((f) => (
                                <tr key={f.id}>
                                    <td className="td"><span className="h3" style={{ display: 'block' }}>{f.name}</span><span className="sup">{f.path}</span></td>
                                    <td className="td mono">{bytes(f.size)}</td>
                                    <td className="td sub">{when(f.trashed_at)}</td>
                                    <td className="td" style={{ textAlign: 'right' }}>
                                        {f.canEdit && <button type="button" className="btn" onClick={() => router.post(`/file/${f.id}/restore`)}>Restore</button>}
                                    </td>
                                </tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            )}
        </AppLayout>
    );
}
