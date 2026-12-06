#!/usr/bin/env bats
# mt sync, layer 1: the script's own logic, with no device and no server. Every
# test hands a function text or a temp directory and reads back text, and the
# last few hand `mt` itself a command line. A whole run against a stand-in device
# is mt-sync-adb.bats; a real phone, mt-sync-device.bats.

setup() {
    load test_helper
    # shellcheck source=../../docs/self-hosting/files/mt-sync.sh
    source "$SYNC_SCRIPT"
    ADB_TMP="$BATS_TEST_TMPDIR"
}

# --- Spelling: nfc -------------------------------------------------------------

@test "nfc precomposes a letter whose accent falls across a 4 KB boundary" {
    # `iconv -f UTF-8-MAC`, the obvious tool, converts in 4,096-byte buffers and
    # leaves a letter decomposed when it is a buffer's last byte and its accent
    # the next one's first — one name in 14,268 of the real library. Placed there
    # on purpose, because a uniform listing never lands on the boundary.
    { head -c 4095 /dev/zero | tr '\0' x; printf 'a\xcc\x88rts.mp3\n'; } | nfc > "$BATS_TEST_TMPDIR/out"
    run env LC_ALL=C grep -c $'\xcc\x88' "$BATS_TEST_TMPDIR/out"
    [ "$output" = 0 ]
}

@test "nfc passes a line that is not UTF-8 through untouched" {
    printf 'caf\xe9.txt\n' | nfc > "$BATS_TEST_TMPDIR/out"
    printf 'caf\xe9.txt\n' | cmp - "$BATS_TEST_TMPDIR/out"
}

@test "nfc leaves ASCII and already-precomposed names byte for byte" {
    printf 'Heimw\xc3\xa4rts.mp3\nplain.mp3\n' > "$BATS_TEST_TMPDIR/in"
    nfc < "$BATS_TEST_TMPDIR/in" | cmp - "$BATS_TEST_TMPDIR/in"
}

# --- Spelling: sfm_encode ------------------------------------------------------

# The private-use character U+F0xx that macOS's SMB client stores for a reserved
# one, as UTF-8 bytes — EF 80, then 0x80 plus the low byte.
pu() {
    perl -e 'print "\xef\x80", chr(0x80 + hex($ARGV[0]))' "$1"
}

@test "sfm_encode puts back the private-use character for every reserved one" {
    # The table measured against the share: what the server stores for each
    # character the client lists. The size and listed-path columns stay as given.
    printf 'A"B*C:D<E>F?G\\H|I\x01J\x1fK\tname?.mp3\t42\tlisted?\n' | sfm_encode > "$BATS_TEST_TMPDIR/out"
    printf 'A%sB%sC%sD%sE%sF%sG%sH%sI%sJ%sK\tname%s.mp3\t42\tlisted?\n' \
        "$(pu 20)" "$(pu 21)" "$(pu 22)" "$(pu 23)" "$(pu 24)" "$(pu 25)" "$(pu 26)" "$(pu 27)" \
        "$(pu 01)" "$(pu 1f)" "$(pu 25)" | cmp - "$BATS_TEST_TMPDIR/out"
}

@test "sfm_encode encodes only a name's last space or period, per name" {
    # A folder can end in a period as well as a file; a period or space anywhere
    # else is an ordinary character, and only the final one is in the table.
    printf 'Vol. 2./Live \tend .\t5\tx\n' | sfm_encode > "$BATS_TEST_TMPDIR/out"
    printf 'Vol. 2%s/Live%s\tend %s\t5\tx\n' "$(pu 29)" "$(pu 28)" "$(pu 29)" | cmp - "$BATS_TEST_TMPDIR/out"
}

@test "sfm_encode leaves the area root, plain names and non-UTF-8 bytes alone" {
    printf '.\tplain.mp3\t9\tplain.mp3\nGuns N'"'"' Roses/[1987] x\tcaf\xe9.mp3\t1\tcaf\xe9.mp3\n' > "$BATS_TEST_TMPDIR/in"
    sfm_encode < "$BATS_TEST_TMPDIR/in" | cmp - "$BATS_TEST_TMPDIR/in"
}

# --- Small helpers -------------------------------------------------------------

@test "shq quotes a name so the device's shell reads it back unchanged" {
    name="Guns N' Roses \$HOME \"x\" \\ y"
    run sh -c "printf '%s' $(shq "$name")"
    [ "$output" = "$name" ]
}

@test "commify groups thousands with macOS's sed" {
    [ "$(commify 0)" = 0 ]
    [ "$(commify 999)" = 999 ]
    [ "$(commify 1000)" = 1,000 ]
    [ "$(commify 11207)" = 11,207 ]
    [ "$(commify 1234567)" = 1,234,567 ]
}

@test "human_bytes counts in decimal units, as a disk's capacity is quoted" {
    [ "$(human_bytes 999)" = "999 B" ]
    [ "$(human_bytes 1500)" = "1.5 KB" ]
    [ "$(human_bytes 85000000000)" = "85.0 GB" ]
}

# --- What is carried -----------------------------------------------------------

# The source-side find over a fixture tree, one path per line, sorted.
carried() {
    (cd "$1" && find "${MEDIA_FIND[@]}") | tr '\0' '\n' | LC_ALL=C sort
}

@test "the media filter takes any case of an extension and nothing else" {
    src="$BATS_TEST_TMPDIR/src/A/B"
    mkdir -p "$src"
    touch "$src/01.mp3" "$src/02.MP3" "$src/Folder.JPG" "$src/cover.png" "$src/booklet.pdf"
    ALL=0
    build_media_find
    run carried "$BATS_TEST_TMPDIR/src"
    [ "$output" = "$(printf '%s\n' ./A/B/01.mp3 ./A/B/02.MP3 ./A/B/Folder.JPG ./A/B/cover.png)" ]
}

@test "junk is pruned as a folder as well as a file, even with --all" {
    src="$BATS_TEST_TMPDIR/src"
    mkdir -p "$src/A" "$src/.Spotlight-V100/Store"
    touch "$src/A/01.mp3" "$src/A/._01.mp3" "$src/A/.DS_Store" "$src/.Spotlight-V100/Store/x.jpg" "$src/A/notes.txt"
    ALL=1
    build_media_find
    run carried "$src"
    [ "$output" = "$(printf '%s\n' ./A/01.mp3 ./A/notes.txt)" ]
}

# --- Manifests and the plan ----------------------------------------------------

@test "the manifest keeps a folder's files together, ahead of its subfolders" {
    # Sorted whole, `CD 1/` lands between `01 - a.mp3` and `Folder.JPG`, and the
    # push loop visits Album twice.
    printf '%s\n' '10 1001 ./Album/01 - a.mp3' '20 1002 ./Album/CD 1/01 - b.mp3' '30 1003 ./Album/Folder.JPG' '40 1004 ./root.mp3' \
        | LC_ALL=C awk "$ADB_MANIFEST_AWK" | LC_ALL=C sort > "$BATS_TEST_TMPDIR/manifest"
    printf '%s\t%s\t%s\t%s\n' . root.mp3 40 1004  Album '01 - a.mp3' 10 1001  Album Folder.JPG 30 1003 \
        'Album/CD 1' '01 - b.mp3' 20 1002 | cmp - "$BATS_TEST_TMPDIR/manifest"
}

@test "the source manifest spells every name precomposed, and keeps the path the share listed" {
    ADB_SRC="$BATS_TEST_TMPDIR/music"
    make_nfd_file "$ADB_SRC/Blue Öyster Cult/[1976] Agents/03 - Fëar.mp3" 7
    perl -e 'utime $ARGV[0], $ARGV[0], $ARGV[1] or die "$!\n"' 1733400000 \
        "$(nfd "$ADB_SRC/Blue Öyster Cult/[1976] Agents/03 - Fëar.mp3")"
    ALL=0
    build_media_find
    # From somewhere else: the subshell has to span `stat` as well as `find`, or
    # stat resolves the relative paths here and the manifest comes back empty.
    cd /
    adb_manifest_source
    printf '%s\t%s\t%s\t%s\t%s\n' 'Blue Öyster Cult/[1976] Agents' '03 - Fëar.mp3' 7 1733400000 \
        "$(nfd 'Blue Öyster Cult/[1976] Agents/03 - Fëar.mp3')" | cmp - "$ADB_TMP/src.tsv"
}

@test "the plan takes every file when the device is empty, a zero-byte one too" {
    # `NR == FNR` cannot tell an empty first file from the first file, and an
    # unset size reads as 0 — either way a fresh phone would get nothing.
    printf 'A\ta.mp3\t10\t100\tA/a.mp3\nA\tempty.mp3\t0\t100\tA/empty.mp3\n' > "$ADB_TMP/src.tsv"
    : > "$ADB_TMP/dev.tsv"
    adb_todo
    [ "$TODO_FILES" -eq 2 ]
    [ "$TODO_BYTES" -eq 10 ]
    [ "$TODO_UPDATED" -eq 0 ]
}

@test "the plan skips a file present at its size and time and re-sends one whose size differs" {
    printf 'A\ta.mp3\t10\t100\tA/a.mp3\nA\tb.mp3\t20\t100\tA/b.mp3\nA\tc.mp3\t30\t100\tA/c.mp3\n' > "$ADB_TMP/src.tsv"
    printf 'A\ta.mp3\t10\t100\nA\tb.mp3\t19\t100\n' > "$ADB_TMP/dev.tsv"
    adb_todo
    [ "$(cut -f2,5 "$ADB_TMP/todo")" = "$(printf '%s\t%s\n' b.mp3 updated c.mp3 new)" ]
}

@test "the plan re-sends a same-size copy whose time differs, in either direction" {
    # A tag rewritten inside its padding keeps the size (ReplayGain does it to
    # most files), and a file restored from a backup comes back OLDER — both are
    # different bytes the size cannot see.
    printf 'A\tnewer.mp3\t10\t200\tA/newer.mp3\nA\tolder.mp3\t10\t100\tA/older.mp3\nA\tsame.mp3\t10\t100\tA/same.mp3\n' > "$ADB_TMP/src.tsv"
    printf 'A\tnewer.mp3\t10\t100\nA\tolder.mp3\t10\t200\nA\tsame.mp3\t10\t100\n' > "$ADB_TMP/dev.tsv"
    adb_todo
    [ "$(cut -f2 "$ADB_TMP/todo")" = "$(printf '%s\n' newer.mp3 older.mp3)" ]
    [ "$TODO_UPDATED" -eq 2 ]
}

@test "the plan needs a new file's whole size, but only an updated one's growth" {
    # The push replaces the old copy, so re-sending a file that grew by 5 bytes
    # takes 5 more, and one that shrank takes none.
    printf 'A\tgrew.mp3\t105\t200\tA/grew.mp3\nA\tnew.mp3\t40\t200\tA/new.mp3\nA\tshrank.mp3\t90\t200\tA/shrank.mp3\n' > "$ADB_TMP/src.tsv"
    printf 'A\tgrew.mp3\t100\t100\nA\tshrank.mp3\t100\t100\n' > "$ADB_TMP/dev.tsv"
    adb_todo
    [ "$TODO_FILES" -eq 3 ]
    [ "$TODO_BYTES" -eq 235 ]
    [ "$TODO_NEED_BYTES" -eq 45 ]
}

# --- Daylight saving: the disk half's re-stamp ---------------------------------

# A file's modification time, in seconds since the epoch.
mtime_of() {
    stat -f %m "$1"
}

# Create FILE of SIZE bytes with modification time MTIME (epoch seconds) — set
# through utime rather than `touch -t`, which reads its argument in local time.
file_at() {
    mkdir -p "$(dirname "$1")"
    head -c "$2" /dev/zero > "$1"
    perl -e 'utime $ARGV[0], $ARGV[0], $ARGV[1] or die "$!\n"' "$3" "$1"
}

# One server_listing record per argument triple: mtime, size, path.
listing() {
    while [ $# -gt 0 ]; do
        printf '%s\t%s\t%s\0' "$1" "$2" "$3"
        shift 3
    done
}

@test "dst_shift is the zone's own shift, and 0 where the clocks never change" {
    [ "$(TZ=Europe/Berlin dst_shift)" = 3600 ]
    # Southern hemisphere: summer in January, so the offsets subtract the other way.
    [ "$(TZ=Australia/Sydney dst_shift)" = 3600 ]
    [ "$(TZ=Australia/Lord_Howe dst_shift)" = 1800 ]
    [ "$(TZ=UTC dst_shift)" = 0 ]
}

@test "a file exactly the shift off the server, at its size, gets the server's time" {
    disk="$BATS_TEST_TMPDIR/disk"
    t=1591954508
    # Late (written in summer, read in winter), early (the reverse), and a second
    # further out, which is FAT's two-second rounding of an odd server time.
    file_at "$disk/A/late.mp3" 10 $((t + 3600))
    file_at "$disk/A/early.mp3" 10 $((t - 3600))
    file_at "$disk/A/rounded.mp3" 10 $((t + 3601))
    run restamp_shifted "$disk/" 3600 0 < <(listing $t 10 A/late.mp3 $t 10 A/early.mp3 $t 10 A/rounded.mp3)
    [ "$output" = "3 0" ]
    [ "$(mtime_of "$disk/A/late.mp3")" = $t ]
    [ "$(mtime_of "$disk/A/early.mp3")" = $t ]
    [ "$(mtime_of "$disk/A/rounded.mp3")" = $t ]
}

@test "a real change is left for the plan to send" {
    # Same size but off by some other amount: a re-tag, which ID3v2 padding very
    # often makes without changing the size. Off by exactly the shift but at
    # another size: changed content. And a file the disk does not hold at all.
    disk="$BATS_TEST_TMPDIR/disk"
    t=1591954508
    file_at "$disk/A/retagged.mp3" 10 $((t + 1800))
    file_at "$disk/A/beyond.mp3" 10 $((t + 3605))
    file_at "$disk/A/resized.mp3" 11 $((t + 3600))
    run restamp_shifted "$disk/" 3600 0 < <(listing $t 10 A/retagged.mp3 $t 10 A/beyond.mp3 $t 10 A/resized.mp3 $t 10 A/missing.mp3)
    [ "$output" = "0 0" ]
    [ "$(mtime_of "$disk/A/retagged.mp3")" = $((t + 1800)) ]
    [ "$(mtime_of "$disk/A/beyond.mp3")" = $((t + 3605)) ]
    [ "$(mtime_of "$disk/A/resized.mp3")" = $((t + 3600)) ]
}

@test "a dry run counts the shifted files and re-stamps none of them" {
    disk="$BATS_TEST_TMPDIR/disk"
    t=1591954508
    file_at "$disk/A/late.mp3" 10 $((t + 3600))
    run restamp_shifted "$disk/" 3600 1 < <(listing $t 10 A/late.mp3)
    [ "$output" = "1 0" ]
    [ "$(mtime_of "$disk/A/late.mp3")" = $((t + 3600)) ]
}

@test "the server's precomposed name re-stamps a file the disk stores decomposed" {
    # FAT, like APFS here, finds a file by either spelling — so the server's own
    # bytes are enough, and nothing needs translating on the way in.
    disk="$BATS_TEST_TMPDIR/disk"
    t=1591954508
    make_nfd_file "$disk/Blue Öyster Cult/03 - Fear.mp3" 7
    perl -e 'utime $ARGV[0], $ARGV[0], $ARGV[1] or die' $((t + 3600)) "$(nfd "$disk/Blue Öyster Cult/03 - Fear.mp3")"
    run restamp_shifted "$disk/" 3600 0 < <(listing $t 7 'Blue Öyster Cult/03 - Fear.mp3')
    [ "$output" = "1 0" ]
    [ "$(mtime_of "$disk/Blue Öyster Cult/03 - Fear.mp3")" = $t ]
}

@test "the server listing names what rsync carries, through a remote shell's quoting" {
    # The fake ssh does what the real one does with its last argument: hands it to
    # a shell to split. Names with spaces, a quote and a `$` must survive that, and
    # the junk folder and the spreadsheet must not appear.
    server="$BATS_TEST_TMPDIR/server/music"
    file_at "$server/Guns N' Roses/[1987] \$Appetite/01 - Jungle.mp3" 12 1500000000
    file_at "$server/Guns N' Roses/[1987] \$Appetite/Folder.JPG" 3 1500000002
    file_at "$server/Guns N' Roses/[1987] \$Appetite/tracklist.xlsx" 5 1500000004
    file_at "$server/.Spotlight-V100/Store/cover.jpg" 4 1500000006
    ssh() { local last; for last; do :; done; bash -c "$last"; }
    listed() { server_listing | tr '\0\t' '\n|' | LC_ALL=C sort; }
    SRC="$server"
    HOST=fake
    ALL=0
    # From elsewhere, so a relative path cannot pass by accident.
    cd /
    run listed
    [ "$status" -eq 0 ]
    [ "$output" = "$(printf '%s\n' "1500000000|12|Guns N' Roses/[1987] \$Appetite/01 - Jungle.mp3" "1500000002|3|Guns N' Roses/[1987] \$Appetite/Folder.JPG")" ]
}

# --- AppleDouble sidecars ------------------------------------------------------

# A disk holding a track, its sidecar and a folder's sidecar, plus a folder find
# cannot read — what `.Spotlight-V100` and `.Trashes` are on a stick macOS has
# indexed.
sidecar_disk() {
    mkdir -p "$1/A" "$1/.Spotlight-V100"
    touch "$1/A/01.mp3" "$1/A/._01.mp3" "$1/._A"
    chmod 000 "$1/.Spotlight-V100"
}

# sweep_sidecars under main's own shell options, in a bash of its own (see run_sync).
run_sweep() {
    run bash -c 'source "$SYNC_SCRIPT"; set -Eeuo pipefail; TARGET="$1/"; DRY="$2"; sweep_sidecars; echo "swept $SWEPT"' _ "$1" "$2"
    chmod 755 "$1/.Spotlight-V100"
}

@test "the sweep finishes on a disk with a folder it cannot read" {
    # find exits 1 there after doing its job, and under pipefail and `set -e` the
    # count that reads it would end the run before one sidecar was deleted —
    # silently, with the message sent to /dev/null.
    disk="$BATS_TEST_TMPDIR/disk"
    sidecar_disk "$disk"
    run_sweep "$disk" 0
    [ "$status" -eq 0 ]
    output_has "swept 2"
    [ "$(find "$disk" -name '._*' | wc -l | tr -d ' ')" -eq 0 ]
    [ -f "$disk/A/01.mp3" ]
}

@test "a dry run's sweep deletes nothing" {
    disk="$BATS_TEST_TMPDIR/disk"
    sidecar_disk "$disk"
    run_sweep "$disk" 1
    [ "$status" -eq 0 ]
    output_has "swept 0"
    [ "$(find "$disk" -name '._*' | wc -l | tr -d ' ')" -eq 2 ]
}

# --- Arguments -----------------------------------------------------------------

@test "an unknown area is refused" {
    run parse_args films adb:
    [ "$status" -eq 1 ]
    output_has "unknown area 'films'"
}

@test "--attempts needs a positive whole number" {
    run parse_args music adb: --attempts
    [ "$status" -eq 1 ]
    output_has "--attempts needs a number"
    run parse_args music adb: --attempts 0
    [ "$status" -eq 1 ]
    output_has "positive integer"
}

@test "the transport is read off the destination's shape" {
    parse_args music adb:/sdcard/Music -n
    [ "$TRANSPORT" = adb ]
    [ "$DEVICE_DIR" = /sdcard/Music ]
    [ "$DRY" = 1 ]
    parse_args audiobooks /Volumes/MIXSTICK/
    [ "$TRANSPORT" = disk ]
    [ "$SRC" = /var/media/audiobooks ]
}

# --- Platform ------------------------------------------------------------------

@test "it runs on macOS" {
    run require_macos
    [ "$status" -eq 0 ]
}

@test "Windows through Git Bash is told this is macOS only" {
    uname() { echo MINGW64_NT-10.0-26100; }
    run require_macos
    [ "$status" -eq 1 ]
    output_has "macOS only, and this is Windows (MINGW64_NT-10.0-26100)"
}

@test "WSL is named as Windows, although uname says Linux" {
    uname() { echo Linux; }
    export WSL_DISTRO_NAME=Ubuntu
    run require_macos
    [ "$status" -eq 1 ]
    output_has "this is Windows (WSL, Ubuntu)"
}

@test "Linux is named as itself" {
    uname() { echo Linux; }
    unset WSL_DISTRO_NAME
    run require_macos
    [ "$status" -eq 1 ]
    output_has "this is Linux."
}

@test "a run checks the platform before anything else" {
    # Through main, because a check nothing calls would pass every test above.
    run bash -c 'source "$SYNC_SCRIPT"; uname() { echo MINGW64_NT-10.0-26100; }; main music adb:/sdcard/Music' < /dev/null
    [ "$status" -eq 1 ]
    output_has "macOS only, and this is Windows"
}

# --- The entry point: `mt sync` ------------------------------------------------
# What `mt` puts in front of the sync, driven through mt.sh itself. Every one of
# these stops before anything is copied, so none needs a device or a server.

# `mt` and its mt-sync.sh side by side in this test's own bin directory, with
# HOST edited and `mt` executable — what an installed pair looks like. Prints
# the directory.
installed_pair() {
    local dir="$BATS_TEST_TMPDIR/bin"
    mkdir -p "$dir"
    sed 's/^HOST=.*/HOST=example-server/' "$MT_SCRIPT" > "$dir/mt"
    chmod 755 "$dir/mt"
    cp "$SYNC_SCRIPT" "$dir/mt-sync.sh"
    printf '%s' "$dir"
}

@test "mt sync hands its words to the sync, ahead of mt's HOST guard" {
    # The clone's mt.sh still has the placeholder HOST, which stops every other
    # command. Reaching the area check proves the branch comes first, and that
    # the words after `sync` arrive as the sync's own arguments.
    run bash "$MT_SCRIPT" sync jazz adb: < /dev/null
    [ "$status" -eq 1 ]
    output_has "mt sync: unknown area 'jazz'"
    output_lacks "edit HOST"
}

@test "mt sync -h prints the sync's own usage" {
    run bash "$MT_SCRIPT" sync -h < /dev/null
    [ "$status" -eq 0 ]
    output_has "mt sync <area> <destination>"
}

@test "mt sync refuses a target flag wherever it follows sync" {
    # Every other mt command strips these from anywhere on the line. Here that
    # would leave a sync running as though --prod had never been typed.
    for flag in --dev --development --prod --production; do
        run bash "$MT_SCRIPT" sync music adb: "$flag" < /dev/null
        [ "$status" -eq 1 ]
        output_has "$flag means nothing to sync"
        run bash "$MT_SCRIPT" sync "$flag" music /Volumes/MIXSTICK/ < /dev/null
        [ "$status" -eq 1 ]
        output_has "$flag means nothing to sync"
    done
}

@test "a flag typed in front of sync is refused, not stripped" {
    # Then `sync` is not the first word, the branch does not take it, and mt's
    # parse loop removes the flag — the one place it could still go missing. An
    # edited copy, because the placeholder HOST would stop the run first.
    mt="$(installed_pair)/mt"
    for flag in --prod --dev --auth; do
        run bash "$mt" "$flag" sync music adb: < /dev/null
        [ "$status" -eq 1 ]
        output_has "sync takes no --dev, --prod or --auth"
    done
}

@test "an installed mt finds the mt-sync.sh beside it, run by name from anywhere" {
    bin="$(installed_pair)"
    cd /
    run env PATH="$bin:$PATH" mt sync jazz adb: < /dev/null
    [ "$status" -eq 1 ]
    output_has "mt sync: unknown area 'jazz'"
}

@test "mt sync names a missing mt-sync.sh" {
    mkdir -p "$BATS_TEST_TMPDIR/lone"
    cp "$MT_SCRIPT" "$BATS_TEST_TMPDIR/lone/mt"
    run bash "$BATS_TEST_TMPDIR/lone/mt" sync music adb: < /dev/null
    [ "$status" -eq 1 ]
    output_has "sync needs mt-sync.sh installed beside mt, and there is none at $BATS_TEST_TMPDIR/lone/mt-sync.sh"
}

@test "mt-sync.sh run on its own says it is part of mt" {
    run bash "$SYNC_SCRIPT" music adb: < /dev/null
    [ "$status" -eq 1 ]
    output_has "is part of mt and is not run on its own"
}

@test "a disk sync needs mt's HOST edited, through mt or sourced alone" {
    # The disk transport is the only half that talks to the server, so it checks
    # HOST itself — the placeholder through mt, and nothing at all when the file
    # is sourced on its own.
    run bash "$MT_SCRIPT" sync music "$BATS_TEST_TMPDIR" < /dev/null
    [ "$status" -eq 1 ]
    output_has "edit HOST at the top of mt before syncing to a disk"
    run bash -c 'source "$SYNC_SCRIPT"; main music "$1"' _ "$BATS_TEST_TMPDIR" < /dev/null
    [ "$status" -eq 1 ]
    output_has "edit HOST at the top of mt before syncing to a disk"
}
