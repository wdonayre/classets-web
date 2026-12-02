/** Mirrors app/Support/FileKind.php: the kinds the server sends, and how the grid shows them. */
export type Kind = 'image' | 'photo' | 'svg' | 'pdf' | 'video' | 'audio' | 'office' | 'text' | 'archive' | 'font' | 'other';

export interface FileMeta { width?: number; height?: number; duration?: number; pages?: number; slides?: number }

/** Colour and label for the icon tile shown when a file has no picture. */
const TILE: Record<Kind, { color: string; label: string }> = {
    image: { color: '#2f8f5b', label: 'Image' },
    photo: { color: '#2f8f5b', label: 'Photo' },
    svg: { color: '#0e7490', label: 'Image' },
    pdf: { color: '#c0392b', label: 'PDF' },
    video: { color: '#7c3aed', label: 'Video' },
    audio: { color: '#8b5cf6', label: 'Audio' },
    office: { color: '#1d6fb8', label: 'Document' },
    text: { color: '#475569', label: 'Text' },
    archive: { color: '#c98a12', label: 'Archive' },
    font: { color: '#6b7280', label: 'Font' },
    other: { color: '#6b7280', label: 'File' },
};

export function tile(kind: Kind) {
    return TILE[kind] ?? TILE.other;
}

/** "1:24", "12:03", "1:02:30" */
export function duration(s?: number): string | null {
    if (s === undefined || s === null || Number.isNaN(s)) return null;
    const t = Math.round(s);
    const h = Math.floor(t / 3600);
    const m = Math.floor((t % 3600) / 60);
    const sec = String(t % 60).padStart(2, '0');
    return h ? `${h}:${String(m).padStart(2, '0')}:${sec}` : `${m}:${sec}`;
}

/** The small fact shown on a tile: length, pages, slides or size. */
export function tileFact(kind: Kind, meta: FileMeta): string | null {
    if ((kind === 'video' || kind === 'audio') && meta.duration) return duration(meta.duration);
    if (kind === 'pdf' && meta.pages) return `${meta.pages} page${meta.pages === 1 ? '' : 's'}`;
    if (kind === 'office' && meta.slides) return `${meta.slides} slide${meta.slides === 1 ? '' : 's'}`;
    if ((kind === 'image' || kind === 'photo') && meta.width && meta.height) return `${meta.width}×${meta.height}`;
    return null;
}
