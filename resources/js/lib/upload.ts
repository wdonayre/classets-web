import { HttpError, json } from './http';

type Intent =
    | { action: 'done'; version_id: number }
    | { action: 'upload'; upload_id: string; url: string; method: string; headers: Record<string, string> };

async function sha256(file: File): Promise<string> {
    const buf = await file.arrayBuffer();
    const digest = await crypto.subtle.digest('SHA-256', buf);
    return [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

function put(url: string, method: string, headers: Record<string, string>, file: File, onProgress: (f: number) => void) {
    return new Promise<void>((resolve, reject) => {
        const xhr = new XMLHttpRequest();
        xhr.open(method, url);
        Object.entries(headers).forEach(([k, v]) => xhr.setRequestHeader(k, v));
        xhr.upload.onprogress = (e) => e.lengthComputable && onProgress(e.loaded / e.total);
        xhr.onload = () => (xhr.status < 300 ? resolve() : reject(new Error(`Storage refused the upload (${xhr.status}).`)));
        // The browser hides why a cross-site request failed: it is either the connection, or the
        // storage refusing it (wrong keys, or the bucket not allowing this site in its CORS rule).
        xhr.onerror = () => reject(new Error(navigator.onLine
            ? 'The storage didn\'t accept the upload. If this keeps happening, an admin needs to check the storage settings.'
            : 'You\'re offline. Check your connection and try again.'));
        xhr.send(file);
    });
}

/**
 * Browser upload, same path as a device: hash → intent → PUT bytes straight to the one-file
 * storage link → commit. The bytes never pass through the app server (except in the local stand-in).
 */
export async function uploadFile(folderPath: string, file: File, onProgress: (f: number) => void, baseVersionId: number | null = null) {
    onProgress(0);
    const hash = await sha256(file);
    const path = `${folderPath}/${file.name}`;
    let intent: Intent;
    try {
        intent = await json<Intent>('POST', '/web-upload/intent', {
            path,
            sha256: hash,
            size: file.size,
            mime: file.type || null,
            modified_at: new Date(file.lastModified).toISOString(),
            base_version_id: baseVersionId,
        });
    } catch (e) {
        if (e instanceof HttpError && e.status === 409) {
            // A file with this name already exists: upload as the next version of it.
            const current = e.body.current_version_id as number;
            return uploadFile(folderPath, file, onProgress, current);
        }
        throw e;
    }
    if (intent.action === 'upload') {
        await put(intent.url, intent.method, intent.headers, file, onProgress);
        await json('POST', '/web-upload/commit', { upload_id: intent.upload_id });
    }
    onProgress(1);
}
