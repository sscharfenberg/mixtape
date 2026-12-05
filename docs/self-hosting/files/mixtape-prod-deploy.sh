#!/usr/bin/env bash
# /usr/local/bin/mixtape-prod-deploy   — 750 root:mixtape-deploy
#
# Deploy to the production site. Run as the deploy user:
#   sudo -u mixtape-deploy /usr/local/bin/mixtape-prod-deploy          # origin/main
#   sudo -u mixtape-deploy /usr/local/bin/mixtape-prod-deploy <sha>    # a specific commit
#
# The optional SHA is the rollback mechanism: pass a known-good commit to put
# prod back on it. It must already exist on origin (this fetches, it never
# invents commits), and it is checked out detached — the next argument-less
# deploy returns to origin/main.
#
# WHY NOT ROOT: composer install and npm ci execute a large amount of
# third-party install code (npm postinstall hooks in particular). As root, one
# compromised transitive dependency owns the machine. Here that code runs
# unprivileged as mixtape-deploy, which can write nothing outside the site.
#
# WHY THIS LIVES OUTSIDE THE GIT TREE: the script git-resets the very checkout
# it would otherwise live in. Bash reads scripts incrementally, so rewriting the
# running file mid-execution can make it jump to garbage. Installed copy = safe.
#
# Ownership model:
#   /var/www/mixtape.prod        mixtape-deploy:www-data  dirs 2750 files 640
#     -> www-data reads and executes the app, but cannot rewrite prod code
#   storage/, bootstrap/cache    www-data:www-data        dirs 2770
#     -> both write; mixtape-deploy is in the www-data group (dirs are group-
#        writable; this script runs at umask 027, so files stay group-read-only)
#
# The only privileged operations are the two sudoers-allowlisted commands below:
# reloading php-fpm, and running artisan as www-data.

set -Eeuo pipefail

SITE=/var/www/mixtape.prod
BRANCH=main
DEPLOY_USER=mixtape-deploy
DEPLOY_HOME=/home/mixtape-deploy
NVM_DIR=$DEPLOY_HOME/.nvm
# In the deploy user's own home, which no other account can write to — see
# *Concurrency* below for why not /tmp.
LOCKFILE=$DEPLOY_HOME/.mixtape-prod-deploy.lock
# A page a guest can open, on the site's canonical host. The health check asks
# this host for the maintenance bypass first, then for this page.
# NOTE the quotes: unquoted, the angle brackets in the placeholder are parsed as
# shell redirections, and an unedited copy dies with a baffling "No such file or
# directory" instead of saying what is wrong. The guard below says it.
HEALTH_URL="https://<your-domain>/"   # <-- set this

# Deterministic PATH — do not inherit whatever the invoking shell had.
export PATH=/usr/local/bin:/usr/bin:/bin

# 027: files 640, dirs 750 — group (www-data) reads, never writes. This is what
# keeps prod code unwritable by the web user, so do NOT relax it to 002. The one
# file this script creates under storage/ (the icon sprite) only needs to be
# READ by www-data, and 640 with group www-data grants exactly that; the setgid
# bit on storage/ supplies the group.
umask 027

log()  { printf '\n\033[1;36m==> %s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m%s\033[0m\n' "$*" >&2; }
fail() { printf '\033[1;31mFATAL: %s\033[0m\n' "$*" >&2; exit 1; }

# `if`, not `[[ … ]] && fail`: under `set -e` that idiom exits the script when the
# condition is FALSE, because the list returns the test's non-zero status — i.e.
# it would abort here on every correctly-edited copy.
if [[ $HEALTH_URL == *"<your-domain>"* ]]; then
    fail "edit HEALTH_URL at the top of this script before using it"
fi

# Running this as the wrong user silently produces a tree www-data can't read,
# or root-owned files the deploy user can never fix. Refuse instead.
[[ $(id -un) == "$DEPLOY_USER" ]] || fail "run as $DEPLOY_USER, not $(id -un)"
[[ -d $SITE/.git ]] || fail "$SITE is not a git checkout"

# --- Concurrency ---------------------------------------------------------
# Two overlapping deploys would interleave git resets, builds and migrations,
# so the whole run holds an exclusive lock on descriptor 9. The kernel drops it
# when the script exits, however it exits.
#
# Taken in this process, not by re-executing the script under `flock FILE cmd`:
# after an `exec`, nothing written after it in this script runs, so a second
# deploy could only exit 1 without saying why. And the file is in the deploy
# user's home rather than /tmp: in a sticky, world-writable directory any local
# account can create the file first, and under fs.protected_regular (1 from
# systemd's defaults, 2 in 99-hardening.sysctl.conf) the deploy user is then
# refused when it opens someone else's file there — every deploy fails.
# Taken after the user check, because only the deploy user can open this path.
exec 9>"$LOCKFILE" || fail "cannot open the lock file $LOCKFILE"
flock -n 9 || fail "another deploy is already running (lock: $LOCKFILE)"

TARGET_REF="${1:-}"
if [[ -n $TARGET_REF ]]; then
    [[ $TARGET_REF =~ ^[0-9a-f]{7,40}$ ]] || fail "not a commit SHA: '$TARGET_REF'"
fi

cd "$SITE"

# --- Node ---------------------------------------------------------------
# Source nvm explicitly rather than relying on shell init: Debian's stock
# .bashrc returns early for non-interactive shells, so a scripted `bash -lc`
# never reaches the nvm block. `nvm use` with no argument reads the repo's
# .nvmrc (currently "26"), so bumping Node is a repo change plus one
# `nvm install` as this user, then the npm upgrade 03-production-deploy.md
# step 2 gives (each nvm-installed Node brings its own, older npm) — this
# script needs no edit.
[[ -s $NVM_DIR/nvm.sh ]] || fail "nvm not found at $NVM_DIR"
export NVM_DIR
# shellcheck disable=SC1091
. "$NVM_DIR/nvm.sh"
nvm use || fail "no Node matching .nvmrc installed — run: nvm install"
log "Node $(node -v) / npm $(npm -v)"

ARTISAN=(sudo -u www-data /usr/bin/php "$SITE/artisan")

# --- Maintenance mode ----------------------------------------------------
# Snapshot the state BEFORE touching it. If someone put the site into
# maintenance by hand (an incident, a paused rollout), a deploy must not
# silently un-pause it.
if [[ -f storage/framework/maintenance.php ]]; then
    was_down=1
    log "Site was ALREADY in maintenance — it will stay down after this deploy"
else
    was_down=0
fi

# A bypass secret for this deploy alone, so the health check at the end can get
# past the maintenance page to the new code (see there). 32 hex characters from
# the kernel's generator; it dies with `artisan up`, and a copy that has been seen
# opens nothing once the site is back.
BYPASS_SECRET=$(od -An -N16 -tx1 /dev/urandom | tr -d ' \n')

log "Maintenance mode on"
# May fail if the app is not yet bootable (the first deploy has no vendor/) —
# never abort on it; the health check then simply finds the site up. On a site
# that was already down this REPLACES that maintenance's options with these (its
# own secret included): the site stays down, behind this deploy's secret.
"${ARTISAN[@]}" down --render="errors::503" --secret="$BYPASS_SECRET" || true

# Lift maintenance ONLY on success, and only if we put it down ourselves.
# A failed deploy deliberately leaves the site in maintenance: serving new code
# against a half-applied migration is worse than showing a maintenance page.
#
# A failed `up` exits 1, from here: everything else succeeded and "Deploy
# complete" has been printed, but production is still down, and an exit 0 would
# tell `mt deploy --prod` (and whoever reads its last line) otherwise. `exit`
# inside an EXIT trap sets the script's status; a `return` would not.
finish() {
    local rc=$?
    rm -f -- "${COOKIE_JAR:-}"
    if (( rc == 0 )); then
        if (( was_down == 0 )); then
            if "${ARTISAN[@]}" up; then
                log "Maintenance mode off"
            else
                warn ""
                warn "LIFTING MAINTENANCE FAILED — the new code is deployed, but production is still DOWN."
                warn "Lift it by hand:"
                warn "    sudo -u www-data /usr/bin/php $SITE/artisan up"
                exit 1
            fi
        else
            warn "Leaving maintenance mode ON (site was already down before this deploy)."
        fi
    else
        warn ""
        warn "DEPLOY FAILED (exit $rc) — site left in MAINTENANCE MODE on purpose."
        warn "Fix the cause, then re-run the deploy, or roll back:"
        warn "    sudo -u $DEPLOY_USER $0 <last-good-sha>"
        warn "To lift maintenance by hand without deploying:"
        warn "    sudo -u www-data /usr/bin/php $SITE/artisan up"
    fi
    return $rc
}
trap finish EXIT

log "Fetching origin"
git fetch --prune origin
# Prod is deploy-only, never edited in place. A dirty tree means someone hand-
# patched the box; reset --hard would silently destroy it, so stop instead.
# Against HEAD rather than the index, so a patch that was `git add`-ed counts
# too: a bare `git diff` compares the working tree with the index, and a staged
# change there reads as clean.
git diff --quiet HEAD || fail "working tree dirty (staged or not); refusing to deploy"

if [[ -n $TARGET_REF ]]; then
    git cat-file -e "${TARGET_REF}^{commit}" 2>/dev/null \
        || fail "commit $TARGET_REF not found on origin — push it first"
    log "Deploying pinned commit $TARGET_REF (detached; rollback mode)"
    git checkout --detach "$TARGET_REF"
    git reset --hard "$TARGET_REF"
else
    log "Deploying origin/$BRANCH"
    git checkout "$BRANCH"
    git reset --hard "origin/$BRANCH"
fi
log "Now at $(git rev-parse --short HEAD) — $(git log -1 --format=%s)"

log "Composer (no dev, optimized autoloader)"
composer install --no-dev --optimize-autoloader --no-interaction --prefer-dist

log "npm ci"
npm ci

# `npm run build` also runs eslint/stylelint with --fix, which MUTATES tracked
# source files and would leave the tree dirty, breaking the next deploy's clean-
# tree check above. Linting is a dev-machine gate; prod only compiles.
log "Vite build (build-only: no lint --fix on prod)"
npm run type-check
npm run build-only

# The icon sprite (storage/app/public/sprite.svg) is gitignored AND not produced
# by the vite build. Skip this and every icon in the app renders empty.
log "Icon sprite"
npm run icons

log "Storage symlink"
# NOT `artisan storage:link`: that would run as www-data, which cannot write
# into public/ (750, deploy-owned) — by design. public/storage belongs to the
# deployed tree, so the deploy user creates it. `ln -sfn` is exactly what
# storage:link does, minus the framework bootstrap.
ln -sfn "$SITE/storage/app/public" "$SITE/public/storage"

log "Migrations"
"${ARTISAN[@]}" migrate --force

log "Caching config/routes/views/events"
"${ARTISAN[@]}" optimize:clear
"${ARTISAN[@]}" config:cache
"${ARTISAN[@]}" route:cache
"${ARTISAN[@]}" view:cache
"${ARTISAN[@]}" event:cache

log "Reloading php-fpm (clears opcache for the prod pool)"
sudo /usr/bin/systemctl reload php8.4-fpm

# --- Health check --------------------------------------------------------
# WHAT IT PROVES: that php-fpm serves HEALTH_URL with the NEW code — autoload,
# the cached config, the providers, a route, a view and the database, under the
# pool's own php.ini — by requiring a 200 from the real page.
#
# Maintenance is still ON here, and while it is, public/index.php answers from
# storage/framework/maintenance.php BEFORE it loads vendor/autoload.php: the
# pre-rendered 503 comes back whether the new code boots or not, so a 503 only
# proves that nginx reaches fpm. Every artisan step above runs under the CLI's
# php.ini, so an open_basedir, a disable_functions entry or an extension the CLI
# has and the pool lacks passes all of them and 500s every request once `up` runs.
#
# Hence the secret `down` was given. Its route, /<secret> on HEALTH_URL's host,
# is let past the pre-rendered page to the framework, which answers 302 with a
# bypass cookie; with that cookie the page itself is rendered. A site that is
# not in maintenance (the first deploy, where `down` could not run) is asked for
# the page straight away. Redirects are never followed: the bypass must answer
# 302 and the page 200, so a HEALTH_URL whose host now redirects elsewhere (a
# renamed site) fails here instead of testing some other name.
#
# Anything else and maintenance stays ON — the new code is not lifted into view.
log "Health check"
COOKIE_JAR=$(mktemp)
origin=$(printf '%s' "$HEALTH_URL" | sed -E 's#^(https?://[^/]+).*#\1#')
if [[ -f storage/framework/maintenance.php ]]; then
    code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 -c "$COOKIE_JAR" \
        "$origin/$BYPASS_SECRET" || true)
    if [[ $code != 302 ]]; then
        fail "the maintenance bypass returned HTTP $code, not 302 — the new code did not answer; refusing to lift maintenance"
    fi
fi
code=$(curl -s -o /dev/null -w '%{http_code}' --max-time 15 -b "$COOKIE_JAR" "$HEALTH_URL" || true)
case "$code" in
    200) log "Health check OK (HTTP 200 from the new code)" ;;
    *)   fail "health check returned HTTP $code for $HEALTH_URL, not 200 — refusing to lift maintenance" ;;
esac

log "Deploy complete — $(git rev-parse --short HEAD)"
# `finish` (EXIT trap) lifts maintenance mode if we put it down.
