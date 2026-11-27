# Classets web

The Classets web app and API. People sign up and sign in here (Classets accounts, or
Clauth for organizations), browse files, manage folders, access and devices, and set the
owner's cloud storage. The desktop app (`wdonayre/classets`) syncs against this app's API.

> Status: working first version. Classets accounts, workspaces, folders with inherited
> access and travel rules, browser upload/download, versions, trash, thumbnails, people,
> devices (approve, rules, revoke), activity, storage settings (local stand-in or R2), and
> the signed sync API (`docs/api.md`). Not built yet: Clauth sign-in for organizations,
> email confirmation and password reset, direct-sync peer list and relay.

## Stack

- Laravel 12 (PHP 8.4+ locally, 8.5 in production), MySQL in production, SQLite locally
- React 19 + TypeScript through Inertia, built with Vite
- Classets design tokens (Astryx Core + brand) in `resources/css/classets.css`

## Develop

```bash
composer install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed   # adds the local test accounts below
pnpm install
pnpm dev            # Vite
php artisan serve   # http://127.0.0.1:8000
php artisan test
```

### Test accounts (local only)

`php artisan db:seed` (or `migrate:fresh --seed`) creates two accounts in a "Test workspace":

| Email | Role |
|---|---|
| `owner@classets.test` | Owner |
| `member@classets.test` | Member, view only on Photos |

Both use the password `classets-test`, or `CLASSETS_DEMO_PASSWORD` from `.env` if set.
The seeder refuses to run when `APP_ENV=production`.

## Production

Releases are tags: pushing `v1.2.3` makes the server's autodeploy job build that tag
(`composer install --no-dev`, `pnpm build`), back up the database, and hand the archive to
`deploy/deploy.sh`, which unpacks it under `releases/`, links `shared/.env` and
`shared/storage`, migrates and switches `current`. The web server serves `current/public`.
Roll back with `deploy.sh --base <site dir> --tag <older tag>`.

Production `.env` needs at least: `APP_ENV=production`, `APP_DEBUG=false`, `APP_URL`,
MySQL `DB_*`, `CLASSETS_LOCAL_STORAGE=false`, the platform bucket `CLASSETS_R2_*` for built-in
storage (without it every workspace has to bring its own R2 bucket) and `TRUSTED_PROXIES`
when behind a proxy. Run Laravel's scheduler every minute (`php artisan schedule:run`) for
the nightly `classets:storage-tidy` (recounts usage, removes abandoned uploads).

### Storage

Each workspace picks one in Settings → Storage:

- **Built-in**: the platform bucket, under the workspace's own folder (`k7f3q9-william-donayre/`),
  limited to `CLASSETS_BUILTIN_LIMIT_GB` (6 GB). Current files, older versions and trash count;
  thumbnails (kept on this server) don't.
- **Own R2 bucket**: the owner's bucket and keys, no Classets limit.

Objects are readable inside that root: `Photos/beach.jpg` (current), `.versions/<file id>/3-beach.jpg`,
`.trash/<file id>/beach.jpg`, `.uploads/<id>` (in flight). Uploads go to `.uploads/` and the server
copies them into place on commit, so devices never write to a path directly. Usage comes from
Classets' own records, never from Cloudflare. Switching storage is only possible while a workspace
has no files (moving files between buckets is planned).

## Security

- Cloud storage keys, database credentials and sign-in secrets live only in the server's
  `.env`, never in this repo.
- Devices never receive storage keys; the API hands out one-file links that expire.

## Contributing

Run `git config core.hooksPath .githooks` after cloning. The hooks keep commits limited to
the maintainer's account and refuse co-author or generated-by trailers.
