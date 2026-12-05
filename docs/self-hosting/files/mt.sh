#!/usr/bin/env bash
# mt — run commands against the MixTape sites on the server, and copy the
#      library onto a disk or a phone, from your workstation. Install on the
#      workstation, not the server, with mt-sync.sh beside it:
#
#        install -m 755 mt.sh      ~/.local/bin/mt
#        install -m 644 mt-sync.sh ~/.local/bin/mt-sync.sh
#
#   mt artisan down --dev            # dev site into maintenance
#   mt artisan migrate --prod        # migrate production
#   mt artisan route:list --dev      # pipes cleanly: | grep song
#   mt tinker --prod
#   mt logs -f --dev
#   mt deploy                        # rebuild the dev site
#   mt deploy --prod                 # deploy origin/main to production
#   mt sync music /Volumes/<usb-label>/  # copy the music onto a USB stick
#   mt sync audiobooks adb:          # …or onto a phone over USB
#
# The target flag may appear ANYWHERE in the line — `mt artisan down --dev` and
# `mt --dev artisan down` are the same command. It is stripped before the rest
# is forwarded, so artisan never sees it. `sync` is the exception: it runs
# nothing on the server, so it takes no target and refuses one.
#
# DEFAULT IS DEV, ON PURPOSE. Production is only ever touched when you type
# --prod. A forgotten flag can then only hit the throwaway site.
#
# WHY THE TWO TARGETS RUN AS DIFFERENT USERS: this mirrors the ownership model
# the deploy scripts establish, and is not incidental.
#
#   dev   /var/www/mixtape.dev   <admin-user>:www-data, group-writable (2775)
#         -> runs as you, directly. You own the tree; artisan writing as you is
#            exactly right.
#   prod  /var/www/mixtape.prod  mixtape-deploy:www-data, dirs 2750
#         -> your account is NOT in www-data and cannot even read the tree.
#            Runs via `sudo -u www-data`, the same invocation the prod deploy
#            script uses, so everything artisan writes (logs, compiled views,
#            framework cache) stays owned by the runtime user. Running prod
#            artisan as any other identity leaves behind files www-data cannot
#            rewrite, and the failure surfaces much later somewhere confusing.
#
# The prod sudo hop prompts for YOUR password — mixtape-deploy's NOPASSWD rule
# belongs to that account, not yours. That prompt is a feature here: it is one
# more beat of friction between a typo and production.
#
# `deploy` starts the server's deploy script: mixtape-dev-deploy (rebuild what
# the IDE uploaded) or, with --prod, mixtape-prod-deploy as mixtape-deploy.
# Those keep all their own guards (maintenance mode, the dirty-tree refusal, the
# health check); this wrapper bypasses none and adds one: prod deploys
# origin/main, so `mt deploy --prod` refuses while HEAD has commits origin/main
# lacks — such a deploy would report success with older code.
#
# `sync` is the one command that never reaches the server's shell: it copies a
# library area onto a disk or a phone attached to THIS machine. Its code is
# mt-sync.sh, which this script sources; that file's header has the design.
#
# Tab completion for the subcommands, `sync` included, is in `_mt` alongside
# this file.

set -Eeuo pipefail

# The ssh host to reach the server: an alias from ~/.ssh/config, or user@host.
# NOTE the quotes — unquoted, the angle brackets in the placeholder are parsed
# as shell redirections and an unedited copy dies with a baffling "No such file
# or directory" instead of saying what is wrong. The guard below says it.
HOST="<your-server>"          # <-- set this

DEV_SITE=/var/www/mixtape.dev
PROD_SITE=/var/www/mixtape.prod
PHP=/usr/bin/php
DEV_DEPLOY=/usr/local/bin/mixtape-dev-deploy
PROD_DEPLOY=/usr/local/bin/mixtape-prod-deploy
DEPLOY_USER=mixtape-deploy

# Your local clone, for the unpushed-commit check of `mt deploy --prod`. Only
# that command needs it; everything else works with the placeholder.
REPO="<path-to-your-clone>"   # <-- set this

# Shown in `mt help` only; nothing depends on it being reachable.
DEV_URL="https://<your-dev-host>/"

# `mt sync`'s code, installed beside this script. Found through this script's own
# path, so the copy in a clone and the installed one each find their own
# neighbour — the test suite drives the clone's pair without installing either.
SYNC_LIB="$(dirname "${BASH_SOURCE[0]}")/mt-sync.sh"

warn() { printf '\033[1;33m%s\033[0m\n' "$*" >&2; }
fail() { printf '\033[1;31mmt: %s\033[0m\n' "$*" >&2; exit 1; }

# --- `mt sync`: branched off before anything below --------------------------
# A sync's destination is a disk or a phone on THIS machine, so none of what
# follows applies to it. Not the HOST guard: a phone sync never opens an ssh
# connection, and the disk transport checks HOST itself when it needs one. And
# above all not the parse loop, which strips --dev, --prod and --auth from
# anywhere on the line — a target flag would vanish and the sync run as though
# it had never been typed, while --auth would never reach rsync. Branching on
# the FIRST word, before that loop, hands the sync its words untouched; its own
# parser refuses a target flag.
#
# Sourced rather than pasted in: the sync is several times the size of this
# script, and the test suite sources mt-sync.sh to call its functions one at a
# time, which a script that parses its arguments at top level, as this one
# does, cannot offer.
if [[ ${1:-} == sync ]]; then
    if [[ ! -f $SYNC_LIB ]]; then
        fail "sync needs mt-sync.sh installed beside mt, and there is none at $SYNC_LIB"
    fi
    shift
    # shellcheck source=mt-sync.sh
    source "$SYNC_LIB"
    main "$@"
    exit
fi

# `if`, not `[[ … ]] && fail`: under `set -e` that idiom exits the script when
# the condition is FALSE, i.e. it would abort on every correctly-edited copy.
if [[ $HOST == *"<your-server>"* ]]; then
    fail "edit HOST at the top of this script before using it"
fi

usage() {
    cat <<EOF
mt — drive the MixTape sites on the server

USAGE
  mt <command> [args...] [--dev|--prod]

COMMANDS
  artisan <args...>   run artisan on the target site
  tinker              open a tinker REPL
  logs [-f] [-n N]    tail the newest app log (add --auth for auth.log)
  shell               interactive shell in the site directory
  deploy [--fresh]    rebuild the dev site (--fresh: migrate:fresh --seed)
  deploy [<sha>] --prod
                      deploy origin/main (or a SHA: the rollback) to production
  sync <area> <destination> [options]
                      copy music or audiobooks onto a disk or a phone over adb;
                      takes no target (mt sync -h for its options)
  help

TARGET
  --dev    (default)  $DEV_URL
  --prod              the public site — always explicit, prompts for sudo

EXAMPLES
  mt artisan down --dev
  mt artisan up --dev
  mt artisan migrate --prod
  mt artisan route:list --dev | grep song
  mt logs -f --prod
  mt deploy --prod
  mt sync music /Volumes/<usb-label>/
  mt sync audiobooks adb: -n
EOF
}

# --- Parse: pull the target flag out of anywhere in the line ---------------
# Everything that is not a target flag keeps its original order and is
# forwarded verbatim. Done in one pass so `mt artisan foo --prod bar` works.
TARGET=dev
TARGET_SET=0
AUTH_LOG=0
ARGS=()
for arg in "$@"; do
    case "$arg" in
        # Consumed here, like the target flags, so it never reaches `tail`.
        --auth)
            AUTH_LOG=1 ;;
        --dev|--development)
            if [[ $TARGET_SET == 1 && $TARGET != dev ]]; then
                fail "both --dev and --prod given"
            fi
            TARGET=dev;  TARGET_SET=1 ;;
        --prod|--production)
            if [[ $TARGET_SET == 1 && $TARGET != prod ]]; then
                fail "both --dev and --prod given"
            fi
            TARGET=prod; TARGET_SET=1 ;;
        *)
            ARGS+=("$arg") ;;
    esac
done

[[ ${#ARGS[@]} -gt 0 ]] || { usage; exit 1; }

CMD="${ARGS[0]}"
ARGS=("${ARGS[@]:1}")

if [[ $TARGET == prod ]]; then
    SITE=$PROD_SITE
    # Absolute paths: this is what the sudoers rule and the deploy script use.
    RUN_ARTISAN=(sudo -u www-data "$PHP" "$SITE/artisan")
else
    SITE=$DEV_SITE
    RUN_ARTISAN=("$PHP" "$SITE/artisan")
fi

# `artisan tinker` and `shell` on prod need a HOME of their own. www-data's home
# is /var/www, which is deploy-owned by design, so psysh refuses to start
# ("Writing to directory /var/www/.config/psysh is not allowed") and bash cannot
# keep a history there.
#
# A FRESH PRIVATE DIRECTORY PER SESSION, not /tmp. With HOME=/tmp, psysh reads
# and writes /tmp/.config/psysh and bash reads /tmp/.bashrc — fixed names in a
# directory every local account can write to. Whoever creates them first can
# read the session's history, or plant a config.php that psysh loads, or a
# .bashrc that bash runs: code running as www-data, next to the app's secrets.
# So the remote command makes its own: `mktemp -d`, run AS www-data, creates a
# 0700 directory under an unguessable name that only www-data can enter, and the
# EXIT trap removes it when the session ends. HOME and the XDG directories all
# point into it, the runtime one too — unset, psysh would fall back to a fixed
# /tmp/psysh. Written without newlines and quoted by remote_cmd's `printf %q`
# like every other word, so any remote login shell reads it back unchanged.
# Not run with `exec`, or the trap would never get its turn.
PRIVATE_HOME='h=$(mktemp -d) || exit 1; trap "rm -rf -- \"\$h\"" EXIT; '
PRIVATE_HOME+='HOME="$h" XDG_CONFIG_HOME="$h/.config" XDG_DATA_HOME="$h/.local/share" XDG_RUNTIME_DIR="$h" "$@"'

# Points prod tinker's artisan at the private home above. Applied to BOTH entry
# points — `mt tinker --prod` and `mt artisan tinker --prod` — because it is the
# same underlying command either way. Dev is unaffected: it runs as you, with
# your own home.
prod_tinker_env() {
    if [[ $TARGET == prod ]]; then
        RUN_ARTISAN=(sudo -u www-data bash -c "$PRIVATE_HOME" mt-tinker "$PHP" "$SITE/artisan")
    fi
}

# --- Destructive-command guard --------------------------------------------
# These drop or rewind the production database. `migrate:fresh --prod` is one
# fumbled flag away from `migrate:fresh --dev`, and the two outcomes are not
# remotely comparable: dev is reseeded in seconds, prod is user accounts,
# playlists and listen history that exist nowhere else.
#
# Laravel asks too — prod always gets `ssh -tt`, so artisan has a terminal and
# its own "Are you sure?" fires — but that is a yes/no on the far side of the
# connection, after the command has been sent, and a habitual `--force` skips it.
# This one is asked on THIS side, before anything is sent, wants a typed word,
# and no flag answers it.
DESTRUCTIVE_COMMANDS=(migrate:fresh migrate:refresh migrate:reset migrate:rollback db:wipe)

# Whether a word names one of DESTRUCTIVE_COMMANDS the way artisan resolves it.
# Symfony's console takes any unambiguous abbreviation, segment by segment
# (`migrate:fr`, `mig:fresh`, `db:w`), and falls back to ignoring case, so an
# exact comparison lets every one of those through. Matched as artisan matches:
# the same number of `:`-segments, each a prefix of the command's, in any case.
# A word ambiguous between two of them (`migrate:re`) is asked about as well,
# although artisan would refuse it; one segment (`migrate`) never matches, as it
# never resolves to a two-segment command.
is_destructive() {
    local word cmd i
    local -a typed parts
    word=$(printf '%s' "$1" | tr '[:upper:]' '[:lower:]')
    IFS=: read -r -a typed <<< "$word" || true
    for cmd in "${DESTRUCTIVE_COMMANDS[@]}"; do
        IFS=: read -r -a parts <<< "$cmd" || true
        if [[ ${#typed[@]} -ne ${#parts[@]} ]]; then
            continue
        fi
        for (( i = 0; i < ${#parts[@]}; i++ )); do
            if [[ ${parts[i]} != "${typed[i]}"* ]]; then
                continue 2
            fi
        done
        return 0
    done
    return 1
}

# Prints the word of an artisan command line that names a destructive command,
# if one does. The command is not always the first word: leading options are
# skipped (`--no-interaction migrate:fresh`), and so is the word after an option
# written with a space rather than `=` (`--env production migrate:fresh`), since
# that word may be the option's value rather than the command. Generous on
# purpose: a word that only looks like the command costs a question, a command
# that slipped past costs the database.
destructive_word() {
    local a after_option=0
    for a in "$@"; do
        case "$a" in
            -*=*) after_option=0; continue ;;
            -*)   after_option=1; continue ;;
        esac
        if is_destructive "$a"; then
            printf '%s' "$a"
            return 0
        fi
        if [[ $after_option == 0 ]]; then
            return 1
        fi
        after_option=0
    done
    return 1
}

# On prod, demands the typed word PRODUCTION before a destructive artisan
# command is sent; anywhere else, or for any other command, it returns at once.
# Reads the terminal rather than stdin, which may be a pipe, so nothing piped in
# can answer for you — and with no terminal at all, the answer is no.
confirm_destructive() {
    local sub reply
    [[ $TARGET == prod ]] || return 0
    sub=$(destructive_word "$@") || return 0
    warn ""
    warn "  You are about to run '$sub' against PRODUCTION."
    warn "  This destroys or rewinds live data: users, playlists, history."
    warn ""
    printf 'Type the word PRODUCTION to continue: '
    read -r reply < /dev/tty || fail "no terminal to confirm on; aborted"
    [[ $reply == PRODUCTION ]] || fail "aborted"
}

# --- Build the remote command ---------------------------------------------
# printf %q quotes every argument for the REMOTE shell. Without it, ssh
# concatenates the args and the remote shell re-splits them, so anything with a
# space or a glob (`mt artisan make:model "Foo Bar"`) silently arrives wrong.
remote_cmd() {
    local out=""
    local a
    for a in "$@"; do
        out+=" $(printf '%q' "$a")"
    done
    printf '%s' "${out# }"
}

# --- Unpushed-commit guard for `deploy --prod` ------------------------------
# Prod deploys origin/main. Commits on HEAD that origin/main lacks would make
# the deploy "succeed" with older code. Every step FAILS CLOSED: a wrong REPO or
# an unreachable origin would otherwise leave the log empty, which reads as
# "nothing unpushed", and the deploy would go ahead unchecked.
refuse_unpushed() {
    if [[ $REPO == *"<path-to-your-clone>"* ]]; then
        fail "edit REPO at the top of this script before deploying production"
    fi
    if [[ ! -d $REPO/.git ]]; then
        fail "no git repo at $REPO — refusing to deploy unchecked"
    fi
    git -C "$REPO" fetch -q origin \
        || fail "could not reach origin — refusing to deploy against a stale origin/main"
    local ahead
    ahead=$(git -C "$REPO" log --oneline origin/main..HEAD) \
        || fail "could not compare HEAD with origin/main"
    if [[ -n $ahead ]]; then
        warn "HEAD has commits origin/main does not, and prod deploys origin/main:"
        printf '%s\n' "$ahead" >&2
        fail "push (or merge) them first"
    fi
}

# WHY NO `cd` INTO THE SITE: on prod the `cd` would run as YOUR login user,
# which cannot traverse the 2750 mixtape-deploy:www-data tree — only the `sudo`
# that follows switches to www-data. `cd … && sudo …` therefore dies with
# "Permission denied" before sudo is ever reached.
#
# It is not needed anyway: artisan resolves the application base path from its
# own location (`__DIR__` in the artisan script), not from the working
# directory, so an absolute path behaves identically from any cwd. Verify with
# `cd / && php /var/www/mixtape.dev/artisan about` — identical output, including
# the storage symlink check. Absolute paths are also what the sudoers rule pins,
# so this matches how the deploy script invokes artisan.
run_remote() {
    local cmdline="$1"
    # TTY policy:
    #  - prod always forces one (-tt): sudo needs a terminal for the password
    #    prompt even when our own stdout is a pipe.
    #  - dev allocates one only when stdout is a terminal, so piping stays clean
    #    (a TTY makes ssh translate LF to CRLF, which mangles `| grep`).
    if [[ $TARGET == prod ]]; then
        exec ssh -tt "$HOST" "$cmdline"
    elif [[ -t 1 ]]; then
        exec ssh -t "$HOST" "$cmdline"
    else
        exec ssh -T "$HOST" "$cmdline"
    fi
}

case "$CMD" in
    artisan)
        [[ ${#ARGS[@]} -gt 0 ]] || fail "artisan needs a command, e.g. mt artisan down --dev"
        confirm_destructive "${ARGS[@]}"
        if [[ ${ARGS[0]} == tinker ]]; then prod_tinker_env; fi
        run_remote "$(remote_cmd "${RUN_ARTISAN[@]}" "${ARGS[@]}")"
        ;;

    tinker)
        prod_tinker_env
        # Interactive by definition — always wants a TTY on both targets.
        # NOTE the ${ARGS[@]+...} guard: macOS ships bash 3.2, where expanding
        # an EMPTY array under `set -u` is an "unbound variable" abort. Plain
        # "${ARGS[@]}" would therefore break the commonest call of all —
        # `mt tinker --dev`, which has no remaining args. Same guard below.
        exec ssh -tt "$HOST" \
            "$(remote_cmd "${RUN_ARTISAN[@]}" tinker ${ARGS[@]+"${ARGS[@]}"})"
        ;;

    logs)
        # DO NOT hardcode laravel.log. The two sites use different log drivers:
        # dev is `single` (storage/logs/laravel.log), prod is `stack`+`daily`
        # (LOG_STACK=daily in the prod .env), and Laravel's daily driver writes
        # laravel-YYYY-MM-DD.log — so laravel.log does not exist on prod at all.
        # Resolve the newest match on the server rather than guessing here; that
        # is correct for either driver, and keeps working when the date rolls.
        pattern='laravel*.log'
        if [[ $AUTH_LOG == 1 ]]; then
            pattern='auth.log'
        fi

        logs_dir=$(printf '%q' "$SITE/storage/logs")
        tail_args=$(remote_cmd ${ARGS[@]+"${ARGS[@]}"})

        # The glob is deliberately left unquoted so the REMOTE shell expands it;
        # only the directory is quoted. On failure, list what is actually there —
        # "no such file" on a guessed filename is the least useful thing this
        # could say.
        snippet="f=\$(ls -t ${logs_dir}/${pattern} 2>/dev/null | head -1); \
if [ -z \"\$f\" ]; then \
echo 'mt: no log matching ${pattern} in ${SITE}/storage/logs — found:' >&2; \
ls -1 ${logs_dir} 2>&1 >&2 || true; exit 1; fi; \
exec tail ${tail_args} \"\$f\""

        # sudo on prod because the logs live inside a 2750 tree your account
        # cannot traverse — the whole snippet must run as www-data, not just the
        # tail, or the glob itself fails.
        if [[ $TARGET == prod ]]; then
            run_remote "sudo -u www-data bash -c $(printf '%q' "$snippet")"
        else
            run_remote "bash -c $(printf '%q' "$snippet")"
        fi
        ;;

    shell)
        # Here a `cd` IS wanted — the point is to land in the site directory —
        # so on prod it has to happen INSIDE the sudo, as www-data.
        #
        # Not `sudo -u www-data -s`: `-s` runs the target user's login shell,
        # and www-data's is /usr/sbin/nologin by design, so that exits
        # immediately with "This account is currently not available". Name bash
        # explicitly instead, inside PRIVATE_HOME (see prod_tinker_env): its
        # .bashrc and history are then the session's own, never /var/www's —
        # which it cannot write — nor a shared /tmp's.
        if [[ $TARGET == prod ]]; then
            exec ssh -tt "$HOST" \
                "$(remote_cmd sudo -u www-data bash -c "$PRIVATE_HOME" mt-shell \
                    bash -c "cd $(printf '%q' "$SITE") && exec bash -i")"
        else
            exec ssh -tt "$HOST" "cd $(printf '%q' "$SITE") && exec \$SHELL -l"
        fi
        ;;

    deploy)
        # -tt: a deploy runs for minutes and prints colour; Ctrl-C should reach
        # it on the server, not just this end.
        if [[ $TARGET == prod ]]; then
            # A SHA is a deliberate choice (the rollback), not origin/main, so
            # the check does not apply — and must never block a rollback.
            if [[ ${#ARGS[@]} -eq 0 ]]; then
                refuse_unpushed
            fi
            exec ssh -tt "$HOST" \
                "$(remote_cmd sudo -u "$DEPLOY_USER" "$PROD_DEPLOY" ${ARGS[@]+"${ARGS[@]}"})"
        else
            exec ssh -tt "$HOST" "$(remote_cmd "$DEV_DEPLOY" ${ARGS[@]+"${ARGS[@]}"})"
        fi
        ;;

    sync)
        # Reached only when something came BEFORE `sync`, since the branch near
        # the top takes it as the first word — and all the parse loop removes is
        # the target flags and --auth, so one of those was typed in front of it.
        fail "sync takes no --dev, --prod or --auth: the library belongs to neither site (mt sync -h)" ;;

    help|-h|--help)
        usage ;;

    *)
        fail "unknown command '$CMD' (try: mt help)" ;;
esac
