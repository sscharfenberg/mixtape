#!/usr/bin/env bats
# mt sync, layer 2: whole `mt sync <area> adb:` runs against the stand-in in
# fakes/ — a "device" that is a temp folder on this Mac. What these prove is how
# the run is put together: what it refuses, what it copies, what it reports, and
# that it stops. What they cannot prove is anything about the phone's own storage
# (see fakes/adb); that is mt-sync-device.bats.

setup() {
    load test_helper
    export TEST_MEDIA_ROOT="$BATS_TEST_TMPDIR/media"
    export DEVICE="$BATS_TEST_TMPDIR/device/Music"
    export FAKE_ADB_LOG="$BATS_TEST_TMPDIR/adb.log"
    export FAKE_ADB_LISTED_ROOT="$TEST_MEDIA_ROOT"
    export PATH="$FAKES_DIR:$PATH"
    mkdir -p "$TEST_MEDIA_ROOT/music" "$DEVICE"
    : > "$FAKE_ADB_LOG"
}

# A small library spread over several folders, every accented name in it
# DECOMPOSED as the share lists it — including a folder whose own name is the
# only accented part of a track's path.
library() {
    local m="$TEST_MEDIA_ROOT/music"
    make_nfd_file "$m/Equilibrium/[2008] Sagas/06 - Snüffel.mp3" 300
    make_nfd_file "$m/Equilibrium/[2008] Sagas/07 - Heimwärts.mp3" 400
    make_nfd_file "$m/Blue Öyster Cult/[1976] Agents/03 - Reaper.mp3" 500
    make_nfd_file "$m/Blue Öyster Cult/[1976] Agents/Folder.jpg" 50
    make_nfd_file "$m/Insomnium/[2016] Winter's Gate/01 - Winter's Gate.mp3" 600
}

pushes() {
    LC_ALL=C grep -c '^push ' "$FAKE_ADB_LOG" || true
}

# One row of the closing summary, laid out as the summary lays it out.
row() {
    printf '%-18s %12s' "$1" "$2"
}

# Give every file under DIR this modification time (epoch seconds) — a device
# copy whose time no longer matches its source, as a same-size re-tag on the
# server leaves it.
set_mtime() {
    find "$1" -type f -exec perl -e 'utime $ARGV[0], $ARGV[0], @ARGV[1..$#ARGV] or die "$!\n"' "$2" {} +
}

@test "a fresh device gets every file, spelled precomposed" {
    library
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 0 ]
    [ "$(find "$DEVICE" -type f | wc -l | tr -d ' ')" -eq 5 ]
    [ "$(count_decomposed "$DEVICE")" -eq 0 ]
    lists_exactly "$DEVICE" 'Equilibrium/[2008] Sagas/07 - Heimwärts.mp3'
    lists_exactly "$DEVICE" 'Blue Öyster Cult/[1976] Agents/03 - Reaper.mp3'
    output_has "$(row "new files" 5)"
}

# A `?` in a file's name and a `:` in a folder's, listed as the share lists them:
# the server holds U+F025 and U+F022 there (see sfm_encode), and the phone — like
# fakes/adb — refuses a file named with the ASCII one.
reserved_library() {
    local m="$TEST_MEDIA_ROOT/music"
    make_nfd_file "$m/+Soundtracks/The Nightmare Before Christmas/05 - Doctor Finklestein.mp3" 300
    make_nfd_file "$m/+Soundtracks/The Nightmare Before Christmas/06 - What's This?.mp3" 400
    make_nfd_file "$m/+Soundtracks/The Nightmare Before Christmas/07 - Town Meeting Song.mp3" 500
    make_nfd_file "$m/AC:DC/[1980] Back in Black/01 - Hells Bells.mp3" 600
}

@test "reserved characters land in the server's private-use spelling" {
    reserved_library
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 0 ]
    output_has "$(row "new files" 4)"
    lists_exactly "$DEVICE" "/06 - What's This$(printf '\357\200\245').mp3"
    lists_exactly "$DEVICE" "/AC$(printf '\357\200\242')DC/[1980] Back in Black/01 - Hells Bells.mp3"
    # Its siblings arrive too: a refused name fails the whole chunk it is
    # pushed in, so a `?` left in place costs the rest of the folder.
    lists_exactly "$DEVICE" "/07 - Town Meeting Song.mp3"
    [ "$(find "$DEVICE" -mindepth 1 | LC_ALL=C grep -c '[?:]')" -eq 0 ]
}

@test "a second run over reserved characters finds nothing to do" {
    reserved_library
    run_sync music "adb:$DEVICE"
    : > "$FAKE_ADB_LOG"
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 0 ]
    output_has "Nothing to do"
    [ "$(pushes)" -eq 0 ]
}

@test "a same-size copy whose time differs is re-sent, and counted as updated" {
    library
    run_sync music "adb:$DEVICE"
    set_mtime "$DEVICE/Equilibrium" 1500000000
    : > "$FAKE_ADB_LOG"
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 0 ]
    output_has "2 file(s) to copy, 700 B — 2 of them replace a changed copy"
    output_has "$(row "new files" 0)"
    output_has "$(row updated 2)"
    [ "$(pushes)" -eq 2 ]
    # And they now match: the push carries the source's time across.
    : > "$FAKE_ADB_LOG"
    run_sync music "adb:$DEVICE"
    output_has "Nothing to do"
}

@test "replacing copies needs room only for what they grew by" {
    library
    run_sync music "adb:$DEVICE"
    set_mtime "$DEVICE" 1500000000
    export FAKE_DF_FREE_KB=1
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 0 ]
    output_has "$(row updated 5)"
}

@test "a second run finds nothing to do" {
    library
    run_sync music "adb:$DEVICE"
    : > "$FAKE_ADB_LOG"
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 0 ]
    output_has "Nothing to do"
    [ "$(pushes)" -eq 0 ]
}

# The closing hint names the device folder as the prefix an export preset needs,
# and an export preset has one per area: a chapter's stored path is relative to
# the audiobooks root, so the music folder would be the wrong one for it.
@test "a music run names its folder as the export preset's music prefix" {
    library
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 0 ]
    output_has "Exported .m3u playlists go in $DEVICE, with that same path as the export preset's music path prefix."
}

@test "an audiobooks run names its folder as the export preset's audiobook prefix" {
    local books="$BATS_TEST_TMPDIR/device/Audiobooks"
    make_nfd_file "$TEST_MEDIA_ROOT/audiobooks/Stephen King/The Stand/01 - Chapter One.mp3" 300
    mkdir -p "$books"
    run_sync audiobooks "adb:$books"
    [ "$status" -eq 0 ]
    output_has "Use $books as the export preset's audiobook path prefix"
    output_lacks "music path prefix"
}

@test "a dry run lists the plan and touches nothing" {
    library
    run_sync music "adb:$DEVICE" -n
    [ "$status" -eq 0 ]
    output_has "5 file(s) to copy"
    output_has "Equilibrium/[2008] Sagas/07 - Heimwärts.mp3"
    [ "$(find "$DEVICE" -mindepth 1 | wc -l | tr -d ' ')" -eq 0 ]
    [ "$(pushes)" -eq 0 ]
}

@test "a device holding decomposed library names is refused, naming only the outermost" {
    library
    mkdir -p "$DEVICE/$(nfd 'Blue Öyster Cult')/[1976] Agents"
    make_nfd_file "$DEVICE/Equilibrium/[2008] Sagas/07 - Heimwärts.mp3" 400
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 1 ]
    output_has "2 library name(s) on the device are spelled decomposed"
    output_has "$(nfd 'Blue Öyster Cult')"
    output_lacks "Agents"
    output_has "Nothing has been copied"
    [ "$(pushes)" -eq 0 ]
}

@test "decomposed names that are not the library's do not block a sync" {
    library
    make_nfd_file "$DEVICE/@Recycle/Mý Own/nöte.txt" 10
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 0 ]
    output_has "$(row "new files" 5)"
    [ "$(count_decomposed "$DEVICE/@Recycle")" -eq 2 ]
}

@test "a push that keeps failing is retried, then reported by name" {
    library
    export FAKE_ADB_FAIL_PUSH=Heimw
    run_sync music "adb:$DEVICE" --attempts 2
    [ "$status" -eq 1 ]
    output_has "still not on the device after 2 attempt(s)"
    output_has "[2008] Sagas/07 - Heimwärts.mp3"
    # The folders that could be copied were.
    lists_exactly "$DEVICE" 'Blue Öyster Cult/[1976] Agents/03 - Reaper.mp3'
}

@test "a device without the room is refused before a byte moves" {
    library
    export FAKE_DF_FREE_KB=1
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 1 ]
    output_has "Nothing has been copied"
    [ "$(pushes)" -eq 0 ]
}

@test "a device that has not authorised this Mac is refused, naming the dialog" {
    export FAKE_ADB_STATE=unauthorized
    run_sync music "adb:$DEVICE"
    [ "$status" -eq 1 ]
    output_has "reports 'unauthorized' until"
}

@test "a device folder that does not exist is refused, not created" {
    library
    run_sync music "adb:$BATS_TEST_TMPDIR/device/Musik"
    [ "$status" -eq 1 ]
    output_has "does not exist on the device"
    [ ! -e "$BATS_TEST_TMPDIR/device/Musik" ]
}

@test "a relative device path is refused" {
    run_sync music adb:Music
    [ "$status" -eq 1 ]
    output_has "must be absolute"
}

@test "--mirror and rsync flags are refused rather than ignored" {
    run_sync music "adb:$DEVICE" --mirror
    [ "$status" -eq 1 ]
    output_has "--mirror is a disk-only option"
    run_sync music "adb:$DEVICE" --bwlimit=20m
    [ "$status" -eq 1 ]
    output_has "means nothing over adb"
}
