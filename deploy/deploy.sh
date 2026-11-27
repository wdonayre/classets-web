#!/usr/bin/env bash
# Activates one built release of the CLASSETS web app. Run as the site user by the server's
# autodeploy job (which builds the archive: composer --no-dev + vite build), or by hand:
#
#   deploy.sh --base <site dir> --tag v0.1.0 --archive incoming/classets-web-v0.1.0.tar.gz
#   deploy.sh --base <site dir> --tag v0.1.0     # re-activate a release still on the server (rollback)
#   deploy.sh --base <site dir> --list           # releases, * = live
#
# Layout under --base:
#   releases/<tag>/   one unpacked build each (the last 5 are kept)
#   shared/.env       the only configuration; symlinked into each release
#   shared/storage/   thumbnails, logs, sessions: survives every release
#   current           symlink to the live release; the web server serves current/public
set -Eeuo pipefail

BASE=""; TAG=""; ARCHIVE=""; LIST=0
KEEP_RELEASES="${KEEP_RELEASES:-5}"
PHP_BIN="${PHP_BIN:-$(command -v php8.5 || command -v php8.4 || command -v php)}"

while [ $# -gt 0 ]; do
  case "$1" in
    --base)    BASE="$2"; shift 2 ;;
    --tag)     TAG="$2"; shift 2 ;;
    --archive) ARCHIVE="$2"; shift 2 ;;
    --list)    LIST=1; shift ;;
    *) echo "unknown argument: $1" >&2; exit 2 ;;
  esac
done

log()  { printf '[deploy] %s\n' "$*"; }
fail() { printf '[deploy] ERROR: %s\n' "$*" >&2; exit 1; }

[ -n "$BASE" ] || fail "--base is required"
RELEASES="$BASE/releases"; SHARED="$BASE/shared"; CURRENT="$BASE/current"
mkdir -p "$RELEASES" "$SHARED/storage" "$BASE/incoming"

if [ "$LIST" = 1 ]; then
  live="$(readlink -f "$CURRENT" 2>/dev/null || true)"
  for d in "$RELEASES"/*/; do
    [ -d "$d" ] || continue
    d="${d%/}"; mark=" "; [ "$(readlink -f "$d")" = "$live" ] && mark="*"
    printf ' %s %s  (%s)\n' "$mark" "$(basename "$d")" "$(date -r "$d" '+%Y-%m-%d %H:%M')"
  done
  exit 0
fi

[ -n "$TAG" ] || fail "--tag is required"
[[ "$TAG" =~ ^[A-Za-z0-9._-]+$ ]] || fail "tag contains unexpected characters: $TAG"
RELEASE="$RELEASES/$TAG"

if [ -n "$ARCHIVE" ]; then
  [ -f "$ARCHIVE" ] || fail "archive not found: $ARCHIVE"
  [ -d "$RELEASE" ] && { log "release $TAG already exists; replacing it"; rm -rf "$RELEASE"; }
  mkdir -p "$RELEASE"
  log "unpacking $(basename "$ARCHIVE") → $RELEASE"
  tar -xzf "$ARCHIVE" -C "$RELEASE"
  rm -f "$ARCHIVE"
else
  [ -d "$RELEASE" ] || fail "release $TAG is not on the server; see --list"
  log "re-activating release $TAG"
fi
[ -f "$RELEASE/artisan" ] || fail "$RELEASE has no artisan: not a Laravel build"
[ -f "$RELEASE/public/build/manifest.json" ] || fail "$RELEASE has no built assets (public/build)"
[ -f "$SHARED/.env" ] || fail "$SHARED/.env is missing"

ln -sfn "$SHARED/.env" "$RELEASE/.env"
if [ -d "$RELEASE/storage" ] && [ ! -L "$RELEASE/storage" ]; then
  (cd "$RELEASE/storage" && find . -type d -exec mkdir -p "$SHARED/storage/{}" \;)
  rm -rf "$RELEASE/storage"
fi
ln -sfn "$SHARED/storage" "$RELEASE/storage"
mkdir -p "$SHARED/storage/app/private" "$SHARED/storage/framework/"{cache/data,sessions,views} "$SHARED/storage/logs" "$RELEASE/bootstrap/cache"
chmod -R ug+rwX "$SHARED/storage" "$RELEASE/bootstrap/cache" 2>/dev/null || true

artisan() { "$PHP_BIN" "$RELEASE/artisan" "$@" --no-interaction; }

log "rebuilding caches"
rm -f "$RELEASE"/bootstrap/cache/*.php
artisan package:discover >/dev/null
artisan config:clear >/dev/null
log "running migrations"
artisan migrate --force
artisan optimize:clear >/dev/null
artisan optimize

PREVIOUS="$(readlink -f "$CURRENT" 2>/dev/null || true)"
ln -sfn "$RELEASE" "$CURRENT.tmp"
mv -Tf "$CURRENT.tmp" "$CURRENT"
log "current → $TAG"

mapfile -t old < <(ls -1dt "$RELEASES"/*/ 2>/dev/null | sed 's#/$##' | tail -n +$((KEEP_RELEASES + 1)))
for d in "${old[@]:-}"; do
  [ -z "$d" ] && continue
  real="$(readlink -f "$d")"
  { [ "$real" = "$(readlink -f "$CURRENT")" ] || [ "$real" = "$PREVIOUS" ]; } && continue
  log "pruning $(basename "$d")"; rm -rf "$d"
done
log "done: $TAG is live$( [ -n "$PREVIOUS" ] && printf ' (previous: %s)' "$(basename "$PREVIOUS")" )"
