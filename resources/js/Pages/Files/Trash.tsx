import { useState } from 'react';
import { router, usePage } from '@inertiajs/react';
import AppLayout from '@/Layouts/AppLayout';
import { bytes, when } from '@/lib/format';
import type { SharedProps } from '@/types';

interface Props extends SharedProps {
    files: { id: number; name: string; path: string; size: number | null; trashed_at: string; canEdit: boolean }[];
    trashBytes: number;
}

export default function Trash() {
    const { files, trashBytes } = usePage<Props>().props;
    const [confirm, setConfirm] = useState<number | 'all' | null>(null);

    return (
        <AppLayout title="Trash">
            <div className="row" style={{ flexWrap: 'wrap', alignItems: 'flex-end' }}>
                <div style={{ flex: 1, minWidth: 240 }}>
                    <h1 className="h1">Trash</h1>
                    <p className="sub" style={{ margin: '4px 0 0' }}>Files deleted here or on a device. Restore puts them back everywhere they sync. Trash counts toward your storage ({bytes(trashBytes)}).</p>
                </div>
                {files.some((f) => f.canEdit) && (
                    confirm === 'all' ? (
                        <span className="row" style={{ gap: 8 }}>
                            <span className="sup">Delete everything in Trash for good? This can't be undone.</span>
                            <button type="button" className="btn btn-d" onClick={() => router.post('/trash/empty', {}, { onFinish: () => setConfirm(null) })}>Delete for good</button>
                            <button type="button" className="btn" onClick={() => setConfirm(null)}>Cancel</button>
                        </span>
                    ) : (
                        <button type="button" className="btn" onClick={() => setConfirm('all')}>Empty trash · frees {bytes(trashBytes)}</button>
                    )
                )}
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
                                        {f.canEdit && (
                                            <span className="row" style={{ gap: 8, justifyContent: 'flex-end' }}>
                                                {confirm === f.id ? (
                                                    <>
                                                        <button type="button" className="btn btn-d" onClick={() => router.post(`/file/${f.id}/purge`, {}, { onFinish: () => setConfirm(null) })}>Delete for good</button>
                                                        <button type="button" className="btn" onClick={() => setConfirm(null)}>Cancel</button>
                                                    </>
                                                ) : (
                                                    <>
                                                        <button type="button" className="btn" onClick={() => router.post(`/file/${f.id}/restore`)}>Restore</button>
                                                        <button type="button" className="btn" onClick={() => setConfirm(f.id)}>Delete for good</button>
                                                    </>
                                                )}
                                            </span>
                                        )}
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
