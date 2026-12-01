<?php

return [
    /*
     * Whether a workspace may keep files on this server's own disk (the local stand-in for R2).
     * Turn it off in production. Thumbnails always stay on this server. When it is on and the
     * platform bucket below is not set, built-in storage also uses this server's disk (dev).
     */
    'local_storage' => (bool) env('CLASSETS_LOCAL_STORAGE', true),

    /*
     * Built-in storage: one platform R2 bucket shared by every workspace that doesn't bring its
     * own, each in its own folder ("<id>-<slug>/"), with a size limit. Keys stay on this server.
     * Personal workspaces always use it; only organizations may connect their own bucket.
     * A superadmin can set all of these in the web app (Admin → Global storage); values saved
     * there win over these .env fallbacks.
     */
    'builtin' => [
        'account_id' => env('CLASSETS_R2_ACCOUNT_ID'),
        'bucket' => env('CLASSETS_R2_BUCKET', 'classets'),
        'access_key_id' => env('CLASSETS_R2_ACCESS_KEY_ID'),
        'secret_access_key' => env('CLASSETS_R2_SECRET_ACCESS_KEY'),
        'limit_gb' => (float) env('CLASSETS_BUILTIN_LIMIT_GB', 7),   // per workspace, 1 GB = 10^9 bytes
        'warn_percent' => (int) env('CLASSETS_BUILTIN_WARN_PERCENT', 80),
    ],

    /* Step-by-step guide for connecting a Cloudflare R2 bucket, linked from Settings → Storage. */
    'r2_guide_url' => env('CLASSETS_R2_GUIDE_URL', 'https://getclassets.com/guides/r2-storage'),

    /*
     * Proxies whose X-Forwarded-* headers are believed (comma-separated IPs/CIDRs), e.g. the
     * local nginx plus Cloudflare's published ranges. Empty = trust none (direct traffic).
     */
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),
];
