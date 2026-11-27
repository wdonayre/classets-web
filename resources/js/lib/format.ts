export function bytes(n?: number | null): string {
    if (n === null || n === undefined) return '—';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    let i = 0;
    let v = n;
    while (v >= 1000 && i < units.length - 1) {
        v /= 1000;
        i++;
    }
    return `${v >= 10 || i === 0 ? Math.round(v) : v.toFixed(1).replace(/\.0$/, '')} ${units[i]}`;
}

export function ago(iso?: string | null): string {
    if (!iso) return 'never';
    const s = Math.round((Date.now() - new Date(iso).getTime()) / 1000);
    if (s < 45) return 'just now';
    if (s < 3600) return `${Math.round(s / 60)} min ago`;
    if (s < 86400) return `${Math.round(s / 3600)} h ago`;
    if (s < 86400 * 14) return `${Math.round(s / 86400)} days ago`;
    return when(iso);
}

/** "Tue 25 Nov, 9:14 AM" */
export function when(iso?: string | null): string {
    if (!iso) return '—';
    const d = new Date(iso);
    const day = d.toLocaleDateString('en-GB', { weekday: 'short', day: 'numeric', month: 'short' });
    const time = d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' });
    return `${day.replace(',', '')}, ${time}`;
}

export function ext(name: string): string {
    const i = name.lastIndexOf('.');
    return i > 0 ? name.slice(i + 1).toUpperCase().slice(0, 5) : 'FILE';
}

export const TRAVEL_LABEL: Record<string, string> = {
    cloud_direct: 'Cloud + direct',
    direct_only: 'Direct only',
    web_only: 'Web only',
    hidden: 'Hidden',
};

export const TRAVEL_BADGE: Record<string, string> = {
    cloud_direct: 'b-ok',
    direct_only: 'b-info',
    web_only: 'b-warn',
    hidden: 'b-err',
};
