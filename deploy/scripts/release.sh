#!/usr/bin/env bash
#
# Server-side half of a deploy. Runs on the VPS, inside the freshly uploaded
# release, and is shipped with the release itself so the script that activates
# a build is always the one that was committed alongside it.
#
#   usage: bin/release.sh <deploy_path> <release_name>
#
# Layout it assumes and maintains:
#
#   <deploy_path>/
#     shared/.env              written once; host keys and ENV_OVERRIDES are
#                              merged in from GitHub on every deploy
#     shared/storage/          uploads, logs, sessions — survives releases
#     releases/<name>/         one directory per deploy
#     current -> releases/...  what nginx serves
#
set -euo pipefail

DEPLOY_PATH="${1:?deploy path required}"
RELEASE="${2:?release name required}"

RELEASE_DIR="$DEPLOY_PATH/releases/$RELEASE"
SHARED_DIR="$DEPLOY_PATH/shared"
API_DIR="$RELEASE_DIR/CargoApi"
PHP="${PHP_BIN:-php8.5}"

# staging or production — the unit suffix for this environment's queue worker
# and scheduler, taken from the deploy path so one script serves both.
ENV_NAME="$(basename "$DEPLOY_PATH")"

# How many past releases to keep for rollback.
KEEP_RELEASES="${KEEP_RELEASES:-5}"

log()  { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33m ! \033[0m%s\n' "$*"; }
fail() { printf '\033[1;31m!!!\033[0m %s\n' "$*" >&2; exit 1; }

[ -d "$RELEASE_DIR" ] || fail "release $RELEASE was not uploaded to $RELEASE_DIR"
[ -f "$SHARED_DIR/.env" ] || fail "no $SHARED_DIR/.env — run provision.sh and write it before the first deploy"

# ---------------------------------------------------------------------------
# Wire the release into the shared state
# ---------------------------------------------------------------------------
# Keys the deploy job sets from GitHub (see "Render .env overrides" in
# .github/workflows/deploy.yml). Each KEY=VALUE replaces that key's line in
# shared/.env, or is appended if the key is new. Later override lines win.
# Production defaults are added only when the key is absent from
# both shared/.env and the GitHub overrides.
OVERRIDES="$RELEASE_DIR/env.overrides"
if [ -f "$OVERRIDES" ] || [ "$ENV_NAME" = production ]; then
  log "Applying shared .env settings"
  tmp="$(mktemp "$SHARED_DIR/.env.XXXXXX")"
  overrides_input=/dev/null
  [ ! -f "$OVERRIDES" ] || overrides_input="$OVERRIDES"
  awk -v environment="$ENV_NAME" '
    function key(line, name) {
      if (!match(line, /^[[:blank:]]*(export[[:blank:]]+)?[A-Za-z_][A-Za-z0-9_]*[[:blank:]]*=/)) return ""
      name = substr(line, 1, RLENGTH - 1)
      sub(/^[[:blank:]]*(export[[:blank:]]+)?/, "", name)
      sub(/[[:blank:]]+$/, "", name)
      return name
    }
    function default_value(k, value) {
      if (!(k in existing) && !(k in val)) print k "=" value
    }
    FILENAME == ARGV[1] { k = key($0); if (k != "") { if (!(k in val)) order[++n] = k; val[k] = $0 }; next }
    { k = key($0); if (k != "") existing[k] = 1 }
    k != "" && (k in val) { if (!(k in done)) { print val[k]; done[k] = 1 }; next }
    { print }
    END {
      for (i = 1; i <= n; i++) if (!(order[i] in done)) print val[order[i]]
      if (environment == "production") {
        default_value("OWNER_EMAIL_TRANSPORT", "n8n")
        default_value("MARKETING_FACEBOOK_TEST_PAGE_ID", "842180178984507")
        default_value("MARKETING_FACEBOOK_TEST_COMPANY_ID", "01m3rbjg5gz2a183am7n069kc7")
        default_value("MARKETING_PUBLISH_TIME", "09:00")
      }
    }
  ' "$overrides_input" "$SHARED_DIR/.env" > "$tmp"
  rm -f "$OVERRIDES"

  if cmp -s "$tmp" "$SHARED_DIR/.env"; then
    log "  shared/.env already up to date"
  else
    # Names, never values.
    diff "$SHARED_DIR/.env" "$tmp" | sed -nE 's/^> ([A-Za-z_][A-Za-z0-9_]*)=.*/    changed \1/p' | sort -u || true
    cp -p "$SHARED_DIR/.env" "$SHARED_DIR/.env.bak"
    # Written through, not moved over: keeps the file's owner and mode.
    cat "$tmp" > "$SHARED_DIR/.env"
  fi
  rm -f "$tmp"
fi

log "Linking shared .env and storage"

ln -sfn "$SHARED_DIR/.env" "$API_DIR/.env"

# The build ships an empty storage skeleton; shared/storage is the real one.
# Seed anything missing (a first deploy, or a directory Laravel added in a
# later version) without touching files already there.
if [ -d "$RELEASE_DIR/skel/storage" ]; then
  mkdir -p "$SHARED_DIR/storage"
  cp -rn "$RELEASE_DIR/skel/storage/." "$SHARED_DIR/storage/" 2>/dev/null || true
  rm -rf "$RELEASE_DIR/skel"
fi

rm -rf "$API_DIR/storage"
ln -sfn "$SHARED_DIR/storage" "$API_DIR/storage"

# public/storage -> ../storage/app/public, for anything served over HTTP
# (company logos, proof-of-delivery images).
rm -rf "$API_DIR/public/storage"
ln -sfn "$SHARED_DIR/storage/app/public" "$API_DIR/public/storage"

# No chmod over shared/storage here, deliberately.
#
# Permissions on that tree are a provisioning concern: provision.sh owns it to
# the deploy user, sets the setgid bit and a default ACL granting both this
# user and www-data rwX, so everything created later — by a deploy, by
# php-fpm, by the queue worker — already comes out right.
#
# A `chmod -R` on every release would add nothing and would eventually fail:
# php-fpm writes cached views and session files as www-data, and chmod needs
# ownership, which the ACL does not give. The first deploy after the app had
# served a single page would die here, pointing at storage rather than at the
# release that happened to follow.

# ---------------------------------------------------------------------------
# Migrate, then cache. In that order: a cached config that a migration has not
# caught up with is a boot that half works.
# ---------------------------------------------------------------------------
cd "$API_DIR"

log "Prefixing tables"
"$PHP" artisan fms:prefix-tables --no-interaction

log "Running migrations"
"$PHP" artisan migrate --force --no-interaction

# The sidebar and the permission list are rows, not code: a release that adds
# a screen changes NavigationSeeder, and without this the deploy goes green
# while every user keeps the old menu. Both seeders are the platform's
# definition (DatabaseSeeder says so) and safe to repeat — updateOrCreate, and
# NavigationSeeder also drops rows for screens that no longer exist.
#
# Deliberately not the company-level seeders (roles, positions, categories):
# those are each company's own to edit, and RoleSeeder re-syncs a role's
# permissions, which would undo any change the office has made.
log "Refreshing permissions and navigation"
"$PHP" artisan db:seed --class='Database\Seeders\PermissionSeeder' --force --no-interaction
"$PHP" artisan db:seed --class='Database\Seeders\NavigationSeeder' --force --no-interaction

log "Refreshing the published Road2Go rate book"
"$PHP" artisan db:seed --class='Database\Seeders\Road2GoRateBookSeeder' --force --no-interaction

log "Rebuilding caches"
"$PHP" artisan config:cache
"$PHP" artisan route:cache
"$PHP" artisan view:cache
"$PHP" artisan event:cache

# Opt in for one production commit. Never log employee identifiers in Actions.
if [ "$ENV_NAME" = production ] && [ "${SEED_CREW:-no}" = yes ]; then
  log "Previewing live crew accounts"
  "$PHP" artisan cargo:preview-crew-logins --summary --no-interaction
  log "Preparing live crew accounts for HR"
  "$PHP" artisan db:seed --class='Database\Seeders\LiveCrewAccountsSeeder' --force --no-interaction
  log "Checking remaining crew accounts"
  "$PHP" artisan cargo:preview-crew-logins --summary --no-interaction
fi

# ---------------------------------------------------------------------------
# Flip. `ln -sfn` into a temp name then `mv -T` is the atomic part: a rename
# over an existing symlink either happened or did not, so no request ever sees
# a missing `current`.
# ---------------------------------------------------------------------------
log "Activating release $RELEASE"
ln -sfn "$RELEASE_DIR" "$DEPLOY_PATH/current.tmp"
mv -Tf "$DEPLOY_PATH/current.tmp" "$DEPLOY_PATH/current"

# ---------------------------------------------------------------------------
# Tell the long-running processes about it
# ---------------------------------------------------------------------------
# PHP-FPM caches compiled bytecode against the resolved (realpath) file, so a
# reload is what makes the new release's code the code that runs.
log "Reloading PHP-FPM"
sudo -n /usr/bin/systemctl reload "${PHP}-fpm"

# Graceful: workers finish the job in hand, exit, and systemd starts them again
# on the new symlink.
# `queue:restart` alone is not enough. It sets a flag that running workers
# notice and exit on, so systemd's Restart=always brings them back on the new
# release — but it does nothing at all to a worker that is not running, and
# after provisioning it is not: the unit is enabled and left stopped, because
# at that point there is no release for it to run.
#
# So the first deploy would finish green with no worker ever started, and
# every queued job would sit in the table unprocessed, looking like features
# that quietly do nothing.
#
# `systemctl restart` covers both cases, and is still graceful — queue:work
# handles SIGTERM by finishing the job in hand, with TimeoutStopSec=90 to do
# it in. The sudoers rule permits exactly this unit and nothing else.
log "Restarting queue workers"
if sudo -n /usr/bin/systemctl restart "cargo-queue-$ENV_NAME" 2>/dev/null; then
  log "  cargo-queue-$ENV_NAME restarted"
else
  warn "could not restart cargo-queue-$ENV_NAME; signalling running workers instead"
  "$PHP" artisan queue:restart
fi

log "Reloading nginx"
sudo -n /usr/bin/systemctl reload nginx

# ---------------------------------------------------------------------------
# Discord assistant
# ---------------------------------------------------------------------------
# Runs as this user, not as a systemd unit, so it needs no root: a crontab line
# tries to start it every minute and flock lets only one copy run, which also
# brings it back after a crash or a reboot. It runs from `current`, so a
# restart is all it takes to move it onto this release. DISCORD_BOT=on in the
# GitHub environment turns it on; anything else stops it and removes the line.
BOT_SHARED="$SHARED_DIR/discord-bot"
BOT_TAG="cargo-discord-bot-$ENV_NAME"
BOT_RUN="cd '$DEPLOY_PATH/current/discord-bot' && flock -n '$BOT_SHARED/bot.lock' '$BOT_SHARED/node' --env-file='$BOT_SHARED/.env' dist/index.js --instance=$BOT_TAG >> '$BOT_SHARED/bot.log' 2>&1"

stop_bot() {
  pkill -TERM -f -- "--instance=$BOT_TAG" 2>/dev/null || true
  for _ in $(seq 1 20); do
    pgrep -f -- "--instance=$BOT_TAG" >/dev/null 2>&1 || return 0
    sleep 1
  done
  pkill -KILL -f -- "--instance=$BOT_TAG" 2>/dev/null || true
}

mkdir -p "$BOT_SHARED/data"
chmod 700 "$BOT_SHARED/data"

if [ -f "$RELEASE_DIR/bot.env" ]; then
  install -m 600 "$RELEASE_DIR/bot.env" "$BOT_SHARED/.env"
  rm -f "$RELEASE_DIR/bot.env"
fi

# One copy of the runtime in shared/ rather than ~117 MB in every kept release.
# Replaced by rename, never overwritten: a running binary cannot be written to.
if [ -f "$RELEASE_DIR/discord-bot/bin/node" ]; then
  if ! cmp -s "$RELEASE_DIR/discord-bot/bin/node" "$BOT_SHARED/node" 2>/dev/null; then
    install -m 755 "$RELEASE_DIR/discord-bot/bin/node" "$BOT_SHARED/node.new"
    mv -f "$BOT_SHARED/node.new" "$BOT_SHARED/node"
  fi
  rm -rf "$RELEASE_DIR/discord-bot/bin"
fi

if [ -f "$BOT_SHARED/bot.log" ] && [ "$(stat -c %s "$BOT_SHARED/bot.log")" -gt 10485760 ]; then
  tail -c 1048576 "$BOT_SHARED/bot.log" > "$BOT_SHARED/bot.log.tmp" && mv "$BOT_SHARED/bot.log.tmp" "$BOT_SHARED/bot.log"
fi

if ! command -v crontab >/dev/null 2>&1; then
  warn "crontab is not installed, so the Discord assistant cannot be kept running; skipping it"
elif [ "${DISCORD_BOT:-off}" = "on" ] && [ -x "$BOT_SHARED/node" ]; then
  log "Restarting the Discord assistant"
  { crontab -l 2>/dev/null | grep -vF "# $BOT_TAG" || true; echo "* * * * * $BOT_RUN # $BOT_TAG"; } | crontab -
  stop_bot
  nohup setsid bash -c "$BOT_RUN" </dev/null >/dev/null 2>&1 &
  sleep 3
  if pgrep -f -- "--instance=$BOT_TAG" >/dev/null 2>&1; then
    log "  running; log at $BOT_SHARED/bot.log"
    grep -E "Connection code|Connected to Cargo Rush|online on Discord" "$BOT_SHARED/bot.log" | tail -n 3 | sed 's/^/    /' || true
  else
    warn "the Discord assistant did not stay up; last lines of $BOT_SHARED/bot.log:"
    tail -n 15 "$BOT_SHARED/bot.log" 2>/dev/null | sed 's/^/    /' || true
  fi
else
  { crontab -l 2>/dev/null | grep -vF "# $BOT_TAG" || true; } | crontab -
  if pgrep -f -- "--instance=$BOT_TAG" >/dev/null 2>&1; then
    log "Stopping the Discord assistant (DISCORD_BOT is not 'on' for $ENV_NAME)"
    stop_bot
  fi
fi

# ---------------------------------------------------------------------------
# Prune
# ---------------------------------------------------------------------------
log "Pruning old releases (keeping $KEEP_RELEASES)"
cd "$DEPLOY_PATH/releases"
current_target="$(readlink -f "$DEPLOY_PATH/current")"
# shellcheck disable=SC2012
ls -1dt ./*/ 2>/dev/null | tail -n "+$((KEEP_RELEASES + 1))" | while read -r old; do
  old_abs="$(readlink -f "$old")"
  # An `if` rather than `[ … ] && continue`: under `set -e` a bare test that
  # comes out false is a non-zero status at the end of the loop body, and this
  # body runs in a subshell because of the pipe. Not worth the argument.
  if [ "$old_abs" != "$current_target" ]; then
    echo "    removing $(basename "$old_abs")"
    rm -rf "$old_abs"
  fi
done

log "Deployed $RELEASE to $ENV_NAME"
