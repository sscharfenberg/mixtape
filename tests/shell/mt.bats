#!/usr/bin/env bats
# mt (docs/self-hosting/files/mt.sh), everything but `sync`: what reaches the
# server, and what is refused before it does. `mt` ends every command in
# `exec ssh HOST <remote-command>`, so the stand-ins in fakes/server-bin are the
# server — an ssh that logs the remote command and, when asked, runs it here, a
# sudo that drops `-u`, and a php that prints the session it was given. `sync`
# is mt-sync.bats and its neighbours.

setup() {
    load test_helper
    export FAKE_SSH_LOG="$BATS_TEST_TMPDIR/ssh.log"
    export PATH="$FAKES_DIR/server-bin:$PATH"
    : > "$FAKE_SSH_LOG"
    MT="$(installed_mt)"
}

# `mt` as installed, in this test's own directory: HOST edited, and PHP pointed
# at the stand-in so a remote command that is run here reaches something. Prints
# the path.
installed_mt() {
    local dir="$BATS_TEST_TMPDIR/bin"
    mkdir -p "$dir"
    sed -e 's/^HOST=.*/HOST=example-server/' \
        -e "s|^PHP=.*|PHP=$FAKES_DIR/server-bin/php|" \
        "$MT_SCRIPT" > "$dir/mt"
    chmod 755 "$dir/mt"
    printf '%s' "$dir/mt"
}

# Runs a command in a session of its own, which has no controlling terminal, so
# opening /dev/tty fails the way it does under launchd or `ssh -T`. Without it,
# `npm run test:shell` typed into a terminal would hand the confirmation prompt
# that terminal, and the test would sit waiting for somebody to type.
no_terminal() {
    perl -MPOSIX -e '
        my $pid = fork // die "fork: $!\n";
        if ($pid) { waitpid($pid, 0); exit($? >> 8) }
        POSIX::setsid() or die "setsid: $!\n";
        exec @ARGV or die "exec: $!\n";' "$@"
}

# How many calls reached the (stand-in) server.
ssh_calls() {
    wc -l < "$FAKE_SSH_LOG" | tr -d ' '
}

# --- The destructive-command guard --------------------------------------------

@test "a destructive command on prod is asked about, and without a terminal refused unsent" {
    run no_terminal bash "$MT" artisan migrate:fresh --prod < /dev/null
    [ "$status" -eq 1 ]
    output_has "You are about to run 'migrate:fresh' against PRODUCTION"
    output_has "no terminal to confirm on; aborted"
    [ "$(ssh_calls)" -eq 0 ]
}

@test "an abbreviation artisan would resolve is asked about too" {
    # Symfony's console resolves any unambiguous abbreviation, segment by
    # segment, and ignores case when nothing matches exactly — every one of these
    # runs the command named after it.
    for word in migrate:fr mig:fresh db:w d:wipe migrate:rollb MIGRATE:FRESH Db:Wipe migrate:re; do
        run no_terminal bash "$MT" artisan "$word" --prod < /dev/null
        [ "$status" -eq 1 ]
        output_has "You are about to run '$word' against PRODUCTION"
    done
    [ "$(ssh_calls)" -eq 0 ]
}

@test "a leading option does not hide the command, nor does an option's value" {
    run no_terminal bash "$MT" artisan --no-interaction migrate:fresh --prod < /dev/null
    [ "$status" -eq 1 ]
    output_has "'migrate:fresh' against PRODUCTION"
    run no_terminal bash "$MT" artisan --env production db:wipe --prod < /dev/null
    [ "$status" -eq 1 ]
    output_has "'db:wipe' against PRODUCTION"
    run no_terminal bash "$MT" artisan -v --env=production migrate:reset --prod < /dev/null
    [ "$status" -eq 1 ]
    output_has "'migrate:reset' against PRODUCTION"
    [ "$(ssh_calls)" -eq 0 ]
}

@test "an ordinary prod command is sent without a question, plain migrate included" {
    # `migrate` is a prefix of migrate:fresh as a string, but one segment never
    # resolves to a two-segment command — it is the forward migration a deploy runs.
    for words in "migrate" "migrate:status" "--force migrate" "about" "help migrate:fresh"; do
        # shellcheck disable=SC2086
        run no_terminal bash "$MT" artisan $words --prod < /dev/null
        [ "$status" -eq 0 ]
        output_lacks "PRODUCTION"
    done
    [ "$(ssh_calls)" -eq 5 ]
}

@test "on dev a destructive command is sent without a question" {
    run no_terminal bash "$MT" artisan migrate:fresh --dev < /dev/null
    [ "$status" -eq 0 ]
    output_lacks "PRODUCTION"
    [ "$(ssh_calls)" -eq 1 ]
}

# --- A private HOME for tinker and the shell on prod ----------------------------

# One `key=value` line of the stand-in php's report, read back out of $output —
# from a run with FAKE_SSH_RUN=1, so the remote command was carried out here.
field() {
    printf '%s\n' "$output" | sed -n "s/^$1=//p"
}

@test "prod tinker gets a fresh 0700 home of its own, removed when the session ends" {
    export FAKE_SSH_RUN=1
    for entry in "tinker" "artisan tinker"; do
        # shellcheck disable=SC2086
        run no_terminal bash "$MT" $entry --prod < /dev/null
        [ "$status" -eq 0 ]
        home="$(field HOME)"
        [ -n "$home" ]
        [ "$home" != /tmp ]
        [ "$home" != /var/www ]
        [ "$(field HOME_MODE)" = 700 ]
        [ "$(field XDG_CONFIG_HOME)" = "$home/.config" ]
        [ "$(field XDG_DATA_HOME)" = "$home/.local/share" ]
        [ "$(field XDG_RUNTIME_DIR)" = "$home" ]
        [ "$(field ARGS)" = "/var/www/mixtape.prod/artisan tinker" ]
        [ ! -e "$home" ]
    done
}

@test "two prod tinker sessions never share a home" {
    export FAKE_SSH_RUN=1
    run no_terminal bash "$MT" tinker --prod < /dev/null
    first="$(field HOME)"
    run no_terminal bash "$MT" tinker --prod < /dev/null
    [ -n "$first" ]
    [ "$(field HOME)" != "$first" ]
}

@test "tinker's own arguments still arrive one word each through the remote shell" {
    export FAKE_SSH_RUN=1
    run no_terminal bash "$MT" tinker --execute='echo "a b";' --prod < /dev/null
    [ "$status" -eq 0 ]
    [ "$(field ARGS)" = '/var/www/mixtape.prod/artisan tinker --execute=echo "a b";' ]
}

@test "the prod shell runs in the same private home, never HOME=/tmp" {
    run no_terminal bash "$MT" shell --prod < /dev/null
    [ "$status" -eq 0 ]
    run cat "$FAKE_SSH_LOG"
    output_has "mktemp"
    output_has "mt-shell"
    output_lacks "HOME=/tmp"
}
