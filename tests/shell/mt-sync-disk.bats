#!/usr/bin/env bats
# mt sync, layer 2 for the disk transport: whole `mt sync <area> <dir>` runs
# against a "server" that is a temp folder on this Mac. fakes/server-bin/rsync
# hands every call to macOS's own rsync with the host prefix stripped, so the
# plan, the deletions, --max-delete and the exit codes are openrsync's own; what
# these cannot show is anything about ssh or a FAT stick (the destination is an
# APFS temp folder).
#
# What they are here for is the one thing a disk run can destroy: files on the
# destination. A --mirror deletes only what its plan listed, and only once it
# was agreed to — at a terminal, or in advance with --yes.

setup() {
    load test_helper
    export FAKE_RSYNC_LOG="$BATS_TEST_TMPDIR/rsync.log"
    export PATH="$FAKES_DIR/server-bin:$PATH"
    # No daylight-saving shift, so the run skips the server listing (an ssh call)
    # and goes straight to the plan.
    export TZ=UTC
    SERVER="$BATS_TEST_TMPDIR/server"
    DISK="$BATS_TEST_TMPDIR/disk"
    export SERVER
    mkdir -p "$SERVER/music/A" "$DISK"
    : > "$FAKE_RSYNC_LOG"
}

# A whole disk run, as `mt sync` makes it, in a bash of its own (see run_sync in
# test_helper) with stdin from /dev/null — no terminal, as under launchd. The
# server's media root is this test's folder, HOST is set, and the boot-volume
# guard is told `/` is another device: a temp folder sits on the boot volume,
# which is exactly what that guard exists to refuse.
run_disk_sync() {
    run bash -c '
        source "$SYNC_SCRIPT"
        MEDIA_ROOT="$SERVER"
        HOST=fake-server
        stat() {
            if [ "$*" = "-f %d /" ]; then echo 0; else command stat "$@"; fi
        }
        main "$@"' mt-sync "$@" < /dev/null
}

# The library on the server holds a.mp3; the disk holds that and N more it no
# longer has (old1.mp3 …).
disk_with_extras() {
    local i
    printf 'a' > "$SERVER/music/A/a.mp3"
    mkdir -p "$DISK/A"
    cp -p "$SERVER/music/A/a.mp3" "$DISK/A/a.mp3"
    for (( i = 1; i <= $1; i++ )); do
        printf 'x' > "$DISK/A/old$i.mp3"
    done
}

# How many of those extras are still on the disk.
extras_left() {
    find "$DISK/A" -name 'old*.mp3' | wc -l | tr -d ' '
}

@test "with no terminal, --mirror refuses, copying and deleting nothing" {
    disk_with_extras 2
    run_disk_sync music "$DISK/" --mirror
    [ "$status" -eq 1 ]
    output_has "--mirror will DELETE 2 file(s)"
    output_has "no terminal to ask before deleting 2 file(s); nothing was copied or deleted"
    output_has "Re-run with --yes"
    [ "$(extras_left)" -eq 2 ]
    run grep -c '^run:' "$FAKE_RSYNC_LOG"
    [ "$output" = 0 ]
}

@test "--yes agrees in advance, and the run deletes what the plan listed" {
    disk_with_extras 2
    run_disk_sync music "$DISK/" --mirror --yes
    [ "$status" -eq 0 ]
    output_has "--yes: going ahead without asking"
    [ "$(extras_left)" -eq 0 ]
    [ -f "$DISK/A/a.mp3" ]
}

@test "the real run is capped at the plan's count, the plan itself is not" {
    disk_with_extras 3
    run_disk_sync music "$DISK/" --mirror --yes
    [ "$status" -eq 0 ]
    run grep '^plan:' "$FAKE_RSYNC_LOG"
    output_has " --delete "
    output_lacks "--max-delete"
    run grep '^run:' "$FAKE_RSYNC_LOG"
    output_has " --delete --max-delete=3 "
}

@test "more to delete than the plan showed stops at the plan's count, and is not retried" {
    # Between the plan and the copy the library loses a.mp3, so the real run finds
    # two files to delete where the plan agreed to one. keep.mp3 stays on both
    # sides: openrsync deletes nothing at all when the source lists no file.
    disk_with_extras 1
    printf 'k' > "$SERVER/music/A/keep.mp3"
    cp -p "$SERVER/music/A/keep.mp3" "$DISK/A/keep.mp3"
    export FAKE_RSYNC_BEFORE_RUN="rm -f '$SERVER/music/A/a.mp3'"
    run_disk_sync music "$DISK/" --mirror --yes
    [ "$status" -eq 1 ]
    output_has "--mirror will DELETE 1 file(s)"
    output_has "found more to delete than the plan's 1 and stopped there (exit 25)"
    output_lacks "retrying"
    # One of the two went, the other is still there, and keep.mp3 was never at risk.
    [ "$(find "$DISK/A" -name '*.mp3' | wc -l | tr -d ' ')" -eq 2 ]
    [ -f "$DISK/A/keep.mp3" ]
    run grep -c '^run:' "$FAKE_RSYNC_LOG"
    [ "$output" = 1 ]
}

@test "a mirror whose plan deletes nothing runs without --delete, so it can delete nothing" {
    # openrsync reads --max-delete=0 as no limit, so a zero cap is no cap: the
    # flag has to go instead. The library loses a.mp3 after the plan, which with
    # --delete would take it off the disk unasked.
    printf 'a' > "$SERVER/music/A/a.mp3"
    printf 'b' > "$SERVER/music/A/b.mp3"
    mkdir -p "$DISK/A"
    cp -p "$SERVER/music/A/a.mp3" "$DISK/A/a.mp3"
    export FAKE_RSYNC_BEFORE_RUN="rm -f '$SERVER/music/A/a.mp3'"
    run_disk_sync music "$DISK/" --mirror
    [ "$status" -eq 0 ]
    output_has "1 file(s) to copy, 0 to delete"
    [ -f "$DISK/A/a.mp3" ]
    [ -f "$DISK/A/b.mp3" ]
    run grep '^run:' "$FAKE_RSYNC_LOG"
    output_lacks "--delete"
    output_lacks "--max-delete"
}

@test "a disk run sends whole files, and an updated file arrives whole" {
    # The delta algorithm reads the stick's old copy back to rebuild each file;
    # into a USB stick on a LAN that is the slow end (see RSYNC_ARGS).
    printf 'old' > "$SERVER/music/A/a.mp3"
    mkdir -p "$DISK/A"
    cp -p "$SERVER/music/A/a.mp3" "$DISK/A/a.mp3"
    printf 'new' > "$SERVER/music/A/a.mp3"
    perl -e 'utime 1500000000, 1500000000, $ARGV[0] or die "$!\n"' "$SERVER/music/A/a.mp3"
    run_disk_sync music "$DISK/"
    [ "$status" -eq 0 ]
    [ "$(cat "$DISK/A/a.mp3")" = new ]
    run grep '^run:' "$FAKE_RSYNC_LOG"
    output_has " --whole-file "
}

@test "--yes is refused over adb, where nothing asks the question it answers" {
    run_sync music "adb:$BATS_TEST_TMPDIR/device" --yes
    [ "$status" -eq 1 ]
    output_has "--yes answers --mirror's question, and a phone sync never asks it"
}
