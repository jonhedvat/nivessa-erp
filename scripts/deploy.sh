#!/usr/bin/env bash
# Server-side Laravel deploy. Intended path on production: /www/playlist.nivessa.com/app/scripts/deploy.sh
# Does not run Composer — vendor stays as on the server unless you update it separately.
#
# Env (optional):
#   DEPLOY_DIR          — app root (default /www/playlist.nivessa.com/app)
#   DEPLOY_BRANCH       — branch (default main)
#   DEPLOY_MIGRATE      — 1 to run migrations
#   DEPLOY_GIT_REMOTE   — remote name (default: origin if present, else erp, else fail)
#   DEPLOY_SYNC_MODE    — reset (default) | ff-only
#                         reset:   git reset --hard after fetch — server tracked files match
#                                 GitHub exactly (best for CI deploys). .env stays; run
#                                 `php artisan optimize:clear` after (this script does).
#                         ff-only: git merge --ff-only — fails if server diverged or merge
#                                 cannot fast-forward (stricter ops).
set -euo pipefail

DEPLOY_DIR="${DEPLOY_DIR:-/www/playlist.nivessa.com/app}"
DEPLOY_BRANCH="${DEPLOY_BRANCH:-main}"
DEPLOY_MIGRATE="${DEPLOY_MIGRATE:-0}"
DEPLOY_SYNC_MODE="${DEPLOY_SYNC_MODE:-reset}"

cd "$DEPLOY_DIR"

if [ ! -f artisan ]; then
  echo "deploy: artisan not found in $DEPLOY_DIR — wrong directory?"
  exit 1
fi

resolve_git_remote() {
  if [ -n "${DEPLOY_GIT_REMOTE:-}" ] && git remote get-url "${DEPLOY_GIT_REMOTE}" >/dev/null 2>&1; then
    echo "${DEPLOY_GIT_REMOTE}"
  elif git remote get-url origin >/dev/null 2>&1; then
    echo origin
  elif git remote get-url erp >/dev/null 2>&1; then
    echo erp
  else
    echo "deploy: no usable git remote. Add 'origin' or 'erp', or set DEPLOY_GIT_REMOTE. Current remotes:" >&2
    git remote -v >&2
    exit 1
  fi
}

GIT_REMOTE="$(resolve_git_remote)"
echo "deploy: $(date -u) — dir=$DEPLOY_DIR branch=$DEPLOY_BRANCH remote=$GIT_REMOTE sync=$DEPLOY_SYNC_MODE"

# Laravel bootstrap/cache/*.php is often present as *untracked* on the server
# (artisan wrote it before those paths were tracked, or a partial clone). Both
# `git merge` and `git reset --hard` can refuse to touch those paths. `rm -f`
# always clears them; the next git step restores tracked copies from GitHub.
mkdir -p bootstrap/cache
echo "deploy: remove bootstrap cache manifests that may block git (untracked or stale)"
rm -f bootstrap/cache/packages.php bootstrap/cache/services.php bootstrap/cache/events.php bootstrap/cache/connector_module.php
git clean -fdq -- bootstrap/cache/ 2>/dev/null || true

# Trust github.com for git-over-SSH (first fetch on a new server fails without this).
mkdir -p "$HOME/.ssh"
chmod 700 "$HOME/.ssh"
ssh-keyscan -t rsa,ecdsa,ed25519 github.com >> "$HOME/.ssh/known_hosts" 2>/dev/null || true

git fetch "$GIT_REMOTE" "$DEPLOY_BRANCH"

if [ "$DEPLOY_SYNC_MODE" = "ff-only" ]; then
  echo "deploy: DEPLOY_SYNC_MODE=ff-only — safe update (fails if server has diverged or non-FF)"
  git merge --ff-only "${GIT_REMOTE}/${DEPLOY_BRANCH}"
else
  echo "deploy: DEPLOY_SYNC_MODE=reset — working tree = ${GIT_REMOTE}/${DEPLOY_BRANCH} (tracked files)"
  git reset --hard "${GIT_REMOTE}/${DEPLOY_BRANCH}"
fi

# One-time move of app data out of the public web root (Sarah, 2026-11-16).
# The default storage disk used to be public/uploads, which nginx served to
# anyone (settings JSON with API keys, snapshots, customer exports). It is now
# storage/app/erp-data. Copy everything except the public image/document
# folders there, then delete the non-image files (and bug screenshots) from
# public/uploads. Runs once; a marker file stops it repeating.
PRIV="storage/app/erp-data"
MARK="$PRIV/.moved-from-public-uploads"
if [ -d public/uploads ] && [ ! -f "$MARK" ]; then
  echo "deploy: moving app data from public/uploads to $PRIV"
  mkdir -p "$PRIV"
  ASSET_DIRS="img media documents contact_avatars receiving_photos business_logos invoice_logos temp"
  for e in public/uploads/* public/uploads/.[!.]*; do
    [ -e "$e" ] || continue
    n=$(basename "$e")
    case " $ASSET_DIRS " in *" $n "*) continue ;; esac
    cp -a "$e" "$PRIV/"
  done
  EXCL=""
  for d in $ASSET_DIRS; do EXCL="$EXCL -path public/uploads/$d -prune -o"; done
  # shellcheck disable=SC2086
  find public/uploads $EXCL -type f \
    ! -iname '*.png' ! -iname '*.jpg' ! -iname '*.jpeg' ! -iname '*.gif' ! -iname '*.webp' \
    ! -iname '*.svg' ! -iname '*.ico' ! -iname '*.heic' ! -iname '*.bmp' \
    -print > /tmp/erp-public-data-files.txt || true
  # (-delete would imply -depth and ignore the -prune of the asset folders)
  while IFS= read -r f; do rm -f -- "$f" && echo "deploy: removed public copy $f"; done < /tmp/erp-public-data-files.txt
  rm -f /tmp/erp-public-data-files.txt
  rm -rf public/uploads/bug-queue/screenshots
  touch "$MARK"
  echo "deploy: app data move done"
fi

if [ "$DEPLOY_MIGRATE" = "1" ]; then
  echo "deploy: migrate"
  php artisan migrate --force --no-interaction
fi

# NOTE: do NOT write to .env from this script. The server's .env is
# manually managed by the sysadmin; the app's real secrets (including
# INVENTORY_CHECK_IMAP_*) are set directly on the server, not synced
# from GitHub. A previous revision attempted an upsert here and broke
# the deploy pipeline twice (BLOG_API_KEY and later IMAP_PASSWORD).
# If you need a new env var on the server, ask the sysadmin to add it
# to /www/playlist.nivessa.com/app/.env manually.

# Do not use config:cache or route:cache here — Closure routes break route:cache.
echo "deploy: post-git maintenance v2 — ONLY optimize:clear (no config:cache / route:cache)"
php artisan optimize:clear --no-interaction

# Apply the agreed event order quantities. Idempotent (sets exact values), so
# it runs every deploy — no flag-file timing to get stale.
echo "deploy: applying event order seed"
php artisan events:seed-orders --no-interaction || true

php artisan queue:restart 2>/dev/null || true

# Reset FPM OPcache via an in-FPM endpoint. `artisan optimize:clear`
# runs CLI-side and can't touch the OPcache that actually serves the
# live site, so stale compiled Blade bytecode would otherwise keep
# serving old HTML after a deploy. The endpoint auths against APP_KEY
# from .env so only the deploy user (who can read .env) can trigger it.
if [ -r "$DEPLOY_DIR/.env" ]; then
  APP_KEY=$(grep '^APP_KEY=' "$DEPLOY_DIR/.env" | head -1 | cut -d '=' -f 2-)
  APP_KEY="${APP_KEY%\"}"
  APP_KEY="${APP_KEY#\"}"
  if [ -n "$APP_KEY" ]; then
    echo "deploy: resetting FPM OPcache via /opcache-reset.php"
    curl -fsS --max-time 10 --get --data-urlencode "t=${APP_KEY}" \
      "https://playlist.nivessa.com/opcache-reset.php" \
      || echo "deploy: opcache reset request failed (continuing — next request will still work, just slower)"
  else
    echo "deploy: APP_KEY empty in .env, skipping FPM OPcache reset"
  fi
else
  echo "deploy: .env not readable, skipping FPM OPcache reset"
fi

# Recycle PHP-FPM workers so new code actually goes live. optimize:clear and
# the OPcache endpoint above don't reliably refresh already-running FPM workers
# — changed controller/middleware classes keep serving stale bytecode until the
# workers restart. SIGKILL the pool's workers; the root-owned FPM master
# respawns fresh ones immediately, and they recompile from the new code on disk.
#
# This used to kill workers owned by `whoami`, which silently did nothing
# whenever the deploy ran as anyone other than the pool owner — exactly the case
# for the GitHub Actions deploy user. The result was the worst possible failure:
# a green "Deploy production", new files on disk, and FPM happily serving the
# old bytecode. Target the user that owns the checkout instead, and escalate via
# sudo when we are not that user.
ME=$(whoami)
POOL_USER=$(stat -c '%U' "$DEPLOY_DIR" 2>/dev/null || echo "$ME")
echo "deploy: recycling php-fpm workers owned by $POOL_USER (running as $ME)"

RECYCLED=0
if [ "$POOL_USER" = "$ME" ]; then
  pkill -9 -u "$POOL_USER" -f 'php-?fpm.*pool' 2>/dev/null || true
  RECYCLED=1
elif sudo -n true 2>/dev/null; then
  sudo -n pkill -9 -u "$POOL_USER" -f 'php-?fpm.*pool' 2>/dev/null || true
  RECYCLED=1
elif sudo -n -u "$POOL_USER" true 2>/dev/null; then
  sudo -n -u "$POOL_USER" pkill -9 -u "$POOL_USER" -f 'php-?fpm.*pool' 2>/dev/null || true
  RECYCLED=1
fi

if [ "$RECYCLED" = "0" ]; then
  echo "deploy: ERROR cannot recycle php-fpm workers owned by $POOL_USER while running as $ME."
  echo "deploy: the new code is on disk but FPM is still serving the old bytecode."
  echo "deploy: fix by deploying as $POOL_USER, granting passwordless sudo, or"
  echo "deploy: repairing /opcache-reset.php (it returned non-200 above)."
  exit 1
fi

sleep 3
SMOKE_OK=0
for i in 1 2 3 4 5; do
  CODE=$(curl -s -o /dev/null -w "%{http_code}" -m 15 https://playlist.nivessa.com/login || echo TIMEOUT)
  echo "deploy: post-recycle smoke test attempt $i: HTTP $CODE"
  if [ "$CODE" = "200" ]; then
    SMOKE_OK=1
    break
  fi
  sleep 3
done

if [ "$SMOKE_OK" = "0" ]; then
  echo "deploy: ERROR site did not return 200 after recycling workers."
  exit 1
fi

echo "deploy: done"
