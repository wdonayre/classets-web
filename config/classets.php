<?php

return [
    /*
     * Whether a workspace may keep files on this server's own disk (the local stand-in for R2).
     * Turn it off in production: each workspace then has to connect its own R2 bucket in
     * Settings before anyone can upload. Thumbnails always stay on this server.
     */
    'local_storage' => (bool) env('CLASSETS_LOCAL_STORAGE', true),

    /*
     * Proxies whose X-Forwarded-* headers are believed (comma-separated IPs/CIDRs), e.g. the
     * local nginx plus Cloudflare's published ranges. Empty = trust none (direct traffic).
     */
    'trusted_proxies' => array_values(array_filter(array_map('trim', explode(',', (string) env('TRUSTED_PROXIES', ''))))),
];
