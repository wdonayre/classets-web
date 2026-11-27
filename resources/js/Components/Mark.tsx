/** The Classets mark: a C whose two ends are devices. Colours follow the theme tokens. */
export default function Mark({ size = 28 }: { size?: number }) {
    return (
        <svg width={size} height={size} viewBox="0 0 64 64" aria-hidden="true">
            <rect width="64" height="64" rx="16" style={{ fill: 'var(--color-accent)' }} />
            <path
                d="M39.62 20.97A14 14 0 1 0 39.62 43.03"
                style={{ fill: 'none', stroke: 'var(--color-on-accent)', strokeWidth: 6, strokeLinecap: 'round' }}
            />
            <circle cx="39.62" cy="20.97" r="5.25" style={{ fill: 'var(--color-on-accent)' }} />
            <circle cx="39.62" cy="43.03" r="5.25" style={{ fill: 'var(--color-on-accent)' }} />
        </svg>
    );
}
