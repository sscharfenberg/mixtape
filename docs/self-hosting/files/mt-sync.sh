#!/usr/bin/env bash
# mt-sync.sh — `mt sync`: copy a library area from the server onto a local disk,
#              or onto an Android phone, from your workstation. Built for the
#              case that started it: filling a USB stick that gets plugged into
#              a car.
#
#   mt sync music /Volumes/<usb-label>/             # add what is missing, update what changed
#   mt sync music /Volumes/<usb-label>/ --mirror    # …and delete what the library no longer has
#   mt sync music /Volumes/<usb-label>/ -n          # show the plan, write nothing
#   mt sync audiobooks /Volumes/<usb-label>/Books/
#   mt sync music adb:                              # …or onto the phone, over USB
#   mt sync audiobooks adb:/storage/emulated/0/Audiobooks
#
# PART OF `mt`, NOT A COMMAND OF ITS OWN. `mt` sources this file and calls
# `main`; executed directly it refuses. Install it on the WORKSTATION — the
# machine the disk is plugged into — BESIDE `mt`, which is where `mt` looks for
# it (a missing file is an error `mt sync` names):
#
#   install -m 755 mt.sh      ~/.local/bin/mt
#   install -m 644 mt-sync.sh ~/.local/bin/mt-sync.sh
#
# The server it copies from is `mt`'s HOST; this file has no setting of its own
# for it, and only the disk transport reads it. Tab completion for the areas,
# destinations and flags is in `_mt` alongside this file.
#
# WHY A SUBCOMMAND THAT SHARES ALMOST NOTHING WITH `mt`. Every other `mt`
# command ends in `exec ssh HOST <remote-command>`, and everything below its
# parser — the `printf %q` quoting for the remote shell, the TTY policy, the
# `sudo -u www-data` hop, resolving --dev/--prod to a site directory — exists to
# run something ON the server. A sync's destination is a path on THIS machine
# and needs none of it, so `mt` branches here BEFORE any of that and the two
# share only the entry point, HOST and `mt help`. The one thing that must not
# carry over is the target flag: the media library belongs to neither site (both
# read the same collection), so `mt sync … --prod` would otherwise parse cleanly
# and mean nothing. parse_args refuses it instead — a refused flag is not an
# inert one.
#
# TWO TRANSPORTS, ONE COMMAND, because everything above the wire is the same
# question. A destination that is a path is filled by rsync over ssh, straight
# from the server; a destination written `adb:` is an Android device over USB.
# What the two share is every decision that is about the LIBRARY rather than
# about the wire — which areas exist, which files are worth carrying and the
# case-insensitive spelling of that list, what counts as junk, how many times to
# retry, what a summary should say. As two scripts those lists exist twice and
# drift apart silently: the `.JPG` fix below is exactly the kind that lands in
# one copy and not the other. So the transport is the only thing that branches,
# and it is read off the destination's shape. *Transport: adb* further down has
# what a phone needs that a car stick does not.
#
# MIRROR TO THE VOLUME ROOT, NOT INTO A SUBFOLDER — for music, at least. At the
# root, every path on the disk is exactly the area-relative path the database
# stores, so a playlist exported from the app with an EMPTY path prefix resolves
# on the disk verbatim. That is what config/mixtape.php already assumes about a
# car USB stick. Drop the .m3u files at the root beside the artist folders.
#
# ONE-TIME SETUP FOR REMOVABLE MEDIA, worth doing before the first run: stop
# macOS indexing a disk that a head unit has to read, or it writes a Spotlight
# index and an FSEvents log onto it.
#
#   sudo mdutil -i off /Volumes/<usb-label> && sudo rm -rf /Volumes/<usb-label>/.Spotlight-V100
#   touch /Volumes/<usb-label>/.fseventsd/no_log
#
# This does NOT scan the library or touch the database. If files changed on the
# server, `mt artisan app:update` is what tells the app about them; this only
# moves bytes.

# --- Configuration ---------------------------------------------------------

# The parent of the library areas on the server, matching the paths in the
# app's .env (MIXTAPE_MUSIC_PATH, MIXTAPE_AUDIOBOOKS_PATH). Area names below
# line up with the keys of config/mixtape.php `library.paths`.
MEDIA_ROOT=/var/media

# The same library as this workstation sees it, which is what the adb transport
# reads: `adb push` takes a LOCAL path, so that half copies from the mounted
# share and never opens an ssh connection. It matches the default .m3u path
# prefix in config/mixtape.php because it is the same answer to the same
# question — where the files are from the point of view of this machine.
LOCAL_MEDIA_ROOT=/Volumes/media

# What a player actually needs: the audio, plus the folder image a head unit
# shows as cover art. Everything else on the server side is left behind —
# spreadsheets, helper scripts and OS junk that has accumulated in the tree
# have no business on a car stick. Widen with --all.
#
# The audio list deliberately mirrors config/mixtape.php `scan.extensions`
# (mp3 today, "kept configurable for m4b/flac later") — if the scanner learns a
# format, this is the other place to teach it.
#
# WRITTEN AS CHARACTER CLASSES BECAUSE RSYNC'S PATTERNS ARE CASE-SENSITIVE, and
# the scanner's are not: it matches extensions case-insensitively, so the library
# legitimately holds a `.JPG` next to 1,100 `.jpg`. A plain `*.jpg` skips those
# two covers and reports nothing — the album simply arrives without art.
MEDIA_GLOBS=('*.[Mm][Pp]3' '*.[Jj][Pp][Gg]' '*.[Jj][Pp][Ee][Gg]' '*.[Pp][Nn][Gg]')

# Junk excluded in BOTH directions and in --all mode too: what macOS and
# Windows scatter over a removable disk, and what Samba clients leave in the
# library. Same list as config/mixtape.php `scan.cleanup_masks`, plus the
# volume-level directories only a desktop OS creates.
JUNK_GLOBS=(
    '._*' '.DS_Store' '.Spotlight-V100' '.fseventsd' '.Trashes'
    '.TemporaryItems' '.apdisk' 'Thumbs.db' 'AlbumArt*' '*.gp5'
    'System Volume Information' '$RECYCLE.BIN'
)

# Where a half-written file waits for the next run. It is a directory rather
# than rsync's default in-place partial for one reason that matters here: a
# truncated .mp3 sitting in an album folder is a file the head unit will happily
# try to play. Kept out of the visible tree, and excluded from transfer.
PARTIAL_DIR=.mt-sync-partial

# How far apart two modification times may be and still count as the same, in
# seconds: FAT stores them at two-second granularity. rsync's --modify-window and
# the daylight-saving re-stamp (restamp_shifted) both read this one value,
# because a tolerance written twice can disagree with itself.
MODIFY_WINDOW=1

# An interrupted transfer must FAIL rather than hang, or there is nothing for
# the retry loop to retry. --timeout is rsync's own I/O timeout; a stalled
# connection dies inside two minutes instead of waiting on the kernel.
IO_TIMEOUT=120
CONNECT_TIMEOUT=20

# Retries are the whole answer to "resumable": rsync is incremental, so a second
# attempt re-sends only what is missing, and --partial means even the file that
# was in flight resumes rather than restarting.
MAX_ATTEMPTS=5

# Keepalives so a dropped link is noticed rather than sat on. openrsync has no
# --rsh, but its `-e program` does accept a command with options.
REMOTE_SHELL='ssh -o ServerAliveInterval=15 -o ServerAliveCountMax=4'

# Where a bare `adb:` puts each area on the device. These are Android's own
# standard media directories, and every player that reads MediaStore looks in
# them — which is what makes a book under Audiobooks/ be offered as a book
# rather than as 674 songs.
DEVICE_MUSIC_DIR=/storage/emulated/0/Music
DEVICE_AUDIOBOOKS_DIR=/storage/emulated/0/Audiobooks

# Files per `adb push`. One call per directory would do — the largest directory
# in this library holds 674 chapters, about 70 KB of command line against a 1 MB
# ARG_MAX — but somebody else's library is not measured, and the chunk is also
# the blast radius of a call that fails.
ADB_CHUNK=200

# --- Output helpers --------------------------------------------------------

note() { printf '\033[1;36m%s\033[0m\n' "$*"; }
warn() { printf '\033[1;33m%s\033[0m\n' "$*" >&2; }
fail() { printf '\033[1;31mmt sync: %s\033[0m\n' "$*" >&2; exit 1; }

# 1234567 -> 1,234,567. Done with sed rather than printf "%'d": that flag needs
# a thousands-grouping locale, and this script forces LC_ALL=C elsewhere.
#
# Plain ERE, one group of three per pass from the right. The GNU shorthand for
# "inside a word" and "end of word" (`\B`, `\>`) does not exist in macOS's sed,
# and a pattern using it does not fail — it matches nothing, so every number
# prints ungrouped. The label and the branch are separate -e arguments because
# BSD sed ends a label only at the end of an argument, not at a `;`.
commify() { printf '%s' "$1" | sed -E -e ':a' -e 's/([0-9])([0-9]{3})($|,)/\1,\2\3/' -e 'ta'; }

# The summary's horizontal rule, defined once because both transports draw the
# same box around a different set of rows.
RULE="────────────────────────────────────────────────────"

# How wide a progress line may be. Read once, because `tput` forks and both
# transports print a line per file or per directory.
WIDTH=100
if [[ -t 1 ]]; then
    WIDTH="$(tput cols 2>/dev/null || echo 100)"
fi

# Bytes as a person reads them. Decimal units, because that is what the disk's
# own capacity is quoted in, so 85 GB here matches 85 GB in Finder. A point for
# the decimal whatever the locale (LC_ALL=C): awk follows LC_NUMERIC, so a German
# Mac would print "1,5 KB" in a summary whose other numbers are not localised.
human_bytes() {
    LC_ALL=C awk -v b="${1:-0}" 'BEGIN {
        split("B KB MB GB TB", u, " ")
        i = 1
        while (b >= 1000 && i < 5) { b /= 1000; i++ }
        printf (i == 1 ? "%d %s" : "%.1f %s"), b, u[i]
    }'
}

usage() {
    cat <<EOF
mt sync — copy a library area from the server to a local disk, or to an Android phone

USAGE
  mt sync <area> <destination> [options] [rsync args...]

AREAS
  music                     $MEDIA_ROOT/music
  audiobooks                $MEDIA_ROOT/audiobooks

DESTINATIONS
  /Volumes/…                a mounted disk, filled by rsync over ssh
  adb:[/device/path]        an Android device over USB, fed from
                            $LOCAL_MEDIA_ROOT/<area>. A bare \`adb:\` uses
                            $DEVICE_MUSIC_DIR for music and
                            $DEVICE_AUDIOBOOKS_DIR for audiobooks

OPTIONS
  --mirror                  also delete files the library no longer has (disks only)
  --yes                     agree to those deletions in advance, for a run with no
                            terminal to ask on (launchd, ssh); never more than the
                            plan lists
  --all                     carry every file, not just audio and cover images
  -n                        show the plan and exit without writing
  --attempts N              retries after a dropped connection (default $MAX_ATTEMPTS)
  -h, --help

Anything else is passed through to rsync (--bwlimit=, --stats, …), which the adb
transport has no use for and refuses rather than ignoring. --dev and --prod are
refused too: the library belongs to neither site.

EXAMPLES
  mt sync music /Volumes/<usb-label>/
  mt sync music /Volumes/<usb-label>/ --mirror
  mt sync audiobooks /Volumes/<usb-label>/Books/ --bwlimit=20m
  mt sync music adb:
  mt sync audiobooks adb: -n
EOF
}

# --- Parse -----------------------------------------------------------------
# Two positionals in order (area, destination); flags may sit anywhere around
# them, and anything unrecognised is forwarded to rsync verbatim. --attempts is
# consumed here so it never reaches rsync, which has no such option, and `mt`'s
# --dev / --prod are refused rather than forwarded.
#
# Everything it decides is a GLOBAL that both transports read — AREA, DEST,
# MIRROR, YES, ALL, DRY, PASSTHROUGH, SRC, DEVICE_DEFAULT, TRANSPORT, DEVICE_DIR. A
# function rather than code at the top level so the test suite can source this
# file without arguments and then hand it arguments of its own.
parse_args() {
    local arg expect_attempts
    expect_attempts=0

    AREA=""
    DEST=""
    MIRROR=0
    YES=0
    ALL=0
    DRY=0
    PASSTHROUGH=()

    for arg in "$@"; do
        if [[ $expect_attempts == 1 ]]; then
            MAX_ATTEMPTS="$arg"
            expect_attempts=0
            continue
        fi
        case "$arg" in
            --mirror)        MIRROR=1 ;;
            --yes)           YES=1 ;;
            --all)           ALL=1 ;;
            -n|--dry-run)    DRY=1 ;;
            --attempts)      expect_attempts=1 ;;
            -h|--help)       usage; exit 0 ;;
            # `mt`'s target flags, which it strips from anywhere on the line for
            # every other command. Here they would fall through to rsync as an
            # unknown option, or — over adb — be refused as an rsync flag, and
            # neither says what is wrong: the library belongs to neither site.
            --dev|--development|--prod|--production)
                fail "$arg means nothing to sync: the library belongs to neither site" ;;
            -*)              PASSTHROUGH+=("$arg") ;;
            *)
                if [[ -z $AREA ]]; then
                    AREA="$arg"
                elif [[ -z $DEST ]]; then
                    DEST="$arg"
                else
                    PASSTHROUGH+=("$arg")
                fi
                ;;
        esac
    done

    if [[ $expect_attempts == 1 ]]; then
        fail "--attempts needs a number"
    fi
    if [[ -z $AREA || -z $DEST ]]; then
        usage
        exit 1
    fi
    if ! [[ $MAX_ATTEMPTS =~ ^[1-9][0-9]*$ ]]; then
        fail "--attempts must be a positive integer, got '$MAX_ATTEMPTS'"
    fi

    # A `case` rather than an associative array: macOS ships bash 3.2, which has
    # none. The same reason `mt` guards its empty-array expansions.
    case "$AREA" in
        music)      SRC="$MEDIA_ROOT/music";      DEVICE_DEFAULT="$DEVICE_MUSIC_DIR" ;;
        audiobooks) SRC="$MEDIA_ROOT/audiobooks"; DEVICE_DEFAULT="$DEVICE_AUDIOBOOKS_DIR" ;;
        *) fail "unknown area '$AREA' (music | audiobooks)" ;;
    esac

    # --- Which transport -------------------------------------------------------
    # Read off the destination's SHAPE, the way rsync itself reads `host:path`: a
    # destination is either a path on this machine or a device, and the two cannot be
    # confused for one another. A flag would have to be remembered; a prefix cannot
    # be left off by accident, because without it the path is simply not there.
    #
    # Deliberately NOT a guess from the path — `/storage/emulated/0/Music` is a
    # perfectly legal local path, and a script that decides what a destination means
    # by pattern-matching it is one mount point away from writing 86 GB to the wrong
    # device.
    TRANSPORT=disk
    DEVICE_DIR=""

    case "$DEST" in
        adb:*)
            TRANSPORT=adb
            DEVICE_DIR="${DEST#adb:}"
            ;;
    esac
}

# --- What is carried, as a find ----------------------------------------------
# Both transports list a source tree with `find` — the adb half the share it
# pushes from, the disk half the server it compares timestamps against — and both
# must see exactly the files rsync's filter rules carry, so the predicate is built
# once, here.

# Appends `( -name g1 -o -name g2 … )` to MEDIA_FIND. A function because both
# halves of the predicate need one and a misplaced `-o` shows up as a silently
# empty file list rather than as an error. An ARRAY rather than a string, because
# two of the junk globs contain spaces and word splitting would turn
# "System Volume Information" into three predicates that match nothing.
append_find_alternation() {
    local glob first
    first=1
    MEDIA_FIND+=('(')
    for glob in "$@"; do
        if [[ $first == 0 ]]; then
            MEDIA_FIND+=(-o)
        fi
        MEDIA_FIND+=(-name "$glob")
        first=0
    done
    MEDIA_FIND+=(')')
}

# The source-side find, built from the SAME two glob lists rsync is handed, so a
# format the scanner learns is taught in one place. The globs are already written
# as character classes to survive rsync's case-sensitive patterns, and
# `find -name` takes them unchanged — which is the whole reason there is one list
# rather than two spellings of it.
#
# The junk group is PRUNED rather than negated, so it covers a directory as well
# as a file: `! -name '.Spotlight-V100'` with `-type f` still descends into one
# and collects the JPEGs a desktop OS left in there.
#
# Only predicates BSD and GNU find both have, because the disk half runs this on
# the server, which is Linux, while the adb half and the test suite run it here.
build_media_find() {
    MEDIA_FIND=(.)
    append_find_alternation "${JUNK_GLOBS[@]}"
    MEDIA_FIND+=(-prune -o -type f)
    if [[ $ALL == 0 ]]; then
        append_find_alternation "${MEDIA_GLOBS[@]}"
    fi
    MEDIA_FIND+=(-print0)
}

# ---------------------------------------------------------------------------
# Transport: adb — an Android device over USB
# ---------------------------------------------------------------------------
#
# WHY adb AND NOT A MOUNT. Copying through a mounted Android device (MacDroid,
# gvfs-mtp, any File Provider) measured ~2.5 MB/s sustained against ~33 MB/s for
# `adb push` over the same cable — 85 GB in ~45 minutes rather than ~10 hours. A
# short test copy to such a mount is deceptively fast because the File Provider
# absorbs it into a local cache and returns before the device has the data; only
# a rate measured over minutes is real. Those mounts also leave Finder's " 2"
# duplicates behind when a write is interrupted halfway.
#
# WHY NOT rsync, WHICH THIS SCRIPT OTHERWISE IS. rsync cannot address an adb
# device at all, and through a File Provider mount it is worse than useless for
# a sync: the mount does not report modification times reliably, so every run
# re-sends the entire library unless --size-only is passed.
#
# WHY NOT `adb push --sync`, WHICH LOOKS LIKE THE WHOLE ANSWER. It decides file by
# file inside the push, so there is no plan to dry-run, count, or weigh against
# the device's free space, and it names each device file after the source's —
# the share's — spelling. It compares timestamps alone, and in practice
# re-pushed files that were already on the device and byte-identical. Here each
# side is listed once and compared by size and modification time (adb_todo).
#
# NO ssh IN THIS HALF. `adb push` reads a LOCAL path, so the source is
# LOCAL_MEDIA_ROOT — the share this workstation already mounts — and HOST is
# never consulted. Staging through a local copy first (server → disk → device)
# would need 86 GB of somewhere to put it for a byte-identical result.
#
# EVERY NAME IS SPELLED THE WAY THE SERVER SPELLS IT, PRECOMPOSED. Three facts
# meet here. macOS's SMB client lists every name DECOMPOSED — `ä` as `a` plus a
# combining diaeresis — whatever the server stores. `adb push` names the device
# file after the path string it is handed. And a phone player does not play a
# playlist line spelled differently from the name the storage lists — Poweramp
# skips it as unplayable. So a
# library pushed straight off the share's listing lands decomposed, plays when
# browsed to, and is skipped by every exported .m3u, whose lines carry the
# database's bytes — the server's own, precomposed. Measured on this collection
# with Poweramp: 845 tracks unplayable from a playlist, and every track under an
# accented FOLDER among them, plain-named or not. A car stick has the same
# decomposed names (see preserves_name_form) and its head unit resolves them
# anyway; a phone player does not.
#
# A DEVICE ALREADY HOLDING DECOMPOSED NAMES IS REFUSED, NOT REPAIRED. Android's
# shared storage is CASEFOLDED: both spellings of a name are one entry (`stat`
# gives one inode for either), so the storage would find the file — it is the
# LISTED spelling, the one a player's scan records, that is wrong. Pushing over
# such a file rewrites a file's name but never a folder's, and renaming in place
# cannot be made reliable from a script: the kernel caches a name's other
# spelling once anything has looked it up, and measured, that cached entry still
# answered 120 s after its folder had moved away — long enough to strand a
# folder mid-rename or to make it read as a clash with itself. A folder deleted
# and pushed again takes the new spelling cleanly, cache or no cache. So
# adb_check_spelling stops the run and says which folders to clear.
#
# Precomposing (NFC) restores the server's spelling because the server's names
# ARE precomposed — `app:audit`'s path-encoding check reports any that are not,
# since a combining accent has no Windows-1252 byte to export it with.
#
# RESERVED CHARACTERS ARE PUT BACK THE SAME WAY. Windows forbids `" * : < > ? \ |`
# and the control characters in a name, so macOS's SMB client writes each one
# through the share as a private-use character — `?` as U+F025, the Services for
# Macintosh table — and the server stores that. Listing the share, the client
# decodes them back to ASCII, and the phone's shared storage refuses a file
# named with any of them: measured, every one of the set fails `adb push` with
# "Operation not permitted", and inside a chunk the failure takes the rest of
# the chunk with it. The private-use spellings themselves are accepted, files
# and folders alike, and they are the bytes an exported playlist carries — so
# sfm_encode re-encodes the listing, and the device is told the server's name.
# A trailing space or period is in the table too (U+F028, U+F029), because
# Windows strips both; a phone would take them, but its name would then differ
# from the playlist's.
#
# Putting them back is never a guess. A name the server holds with a LITERAL
# reserved character, or a literal trailing space or period — written there by
# something other than a Mac — reaches the client as a mangled 8.3 name
# (`PGHHSE~5`), never as itself: measured against this share for every member
# of the set. So a reserved character in the listing can only have come from
# the private-use range.
#
# TWO SPELLINGS, ONE FOR EACH END: a file is OPENED by the name the share listed
# and the device is TOLD the precomposed one. The share cannot be trusted to
# open a precomposed path. Samba compares names byte for byte, so a name the
# client did not list reaches the server in whatever spelling the client
# converts it to — and measured, macOS's client finds the precomposed spelling
# of every Latin-1 accent in this library and not of `ō` (U+014D, in
# `01 - Jorōgumo.mp3`): `stat` by the precomposed path says No such file, by the
# listed one it finds the file, while the server holds it precomposed. Nothing
# documents which characters the client converts back, so the listed spelling is
# the only one this script opens — a `?` included, which the client maps on the
# way out as it did on the way in. And because `adb push` names a device file
# after its source's basename, a file whose basename the server spells
# differently from the listing is pushed on its own, to an explicit device path
# (see adb_push_group).
#
# AND NOTHING HERE DELETES. See the --mirror refusal in run_adb for why that is
# a property of the destination rather than a missing feature.

# POSIX single-quoting for a path interpolated into the DEVICE's shell, which is
# a second shell this half has to quote for. Real library names need it:
# "Guns N' Roses" breaks anything naiver.
shq() { printf "'%s'" "$(printf '%s' "$1" | sed "s/'/'\\\\''/g")"; }

# Every line of stdin in Unicode NFC — the precomposed spelling the server's
# names are in (see *Every name is spelled the way the server spells it* above).
#
# PERL, NOT `iconv -f UTF-8-MAC`, which is the tool macOS seems to offer for
# exactly this. iconv converts in fixed-size buffers and leaves a letter whose
# accent falls across a buffer boundary decomposed: measured, one name in 14,268
# came back unchanged, and that one track would have been pushed decomposed with
# nothing reporting it. Perl normalises each line whole.
#
# A line that is not valid UTF-8 passes through UNTOUCHED rather than stopping
# the run: the device side lists whatever else lives in its folder, and a stray
# Latin-1 name in the owner's own files is no reason to refuse to sync.
nfc() {
    perl -MUnicode::Normalize -MEncode -ne '
        my $s = eval { decode("UTF-8", $_, Encode::FB_CROAK | Encode::LEAVE_SRC) };
        print defined $s ? encode("UTF-8", NFC($s)) : $_'
}

# The manifest's directory and file columns with every reserved character put
# back to the private-use one the server stores (see *Reserved characters are
# put back the same way* above): `"*:<>?\|` and 0x01–0x1F anywhere in a name,
# a space or period only as a name's LAST character. The size column, and
# anything after it, passes through.
#
# PER NAME, NOT PER PATH, because "trailing" belongs to each component:
# `Vol. 2./01.mp3` ends a FOLDER in a period. The area root, which the manifest
# spells ".", is not a name and is left alone — as is any name made of dots
# alone, which the client could not have produced from the table.
#
# BYTES, NOT CHARACTERS: everything it maps is ASCII and everything it writes is
# U+F0xx, whose UTF-8 is EF 80 followed by 0x80 plus the low byte. So a name that
# is not valid UTF-8 needs no special case, unlike in nfc.
sfm_encode() {
    LC_ALL=C perl -ne '
        BEGIN {
            sub pu { "\xef\x80" . chr(0x80 + $_[0]) }
            %sfm = ((map { (chr($_), pu($_)) } 0x01 .. 0x1f),
                    q(") => pu(0x20), q(*) => pu(0x21), q(:) => pu(0x22), q(<) => pu(0x23),
                    q(>) => pu(0x24), q(?) => pu(0x25), q(\\) => pu(0x26), q(|) => pu(0x27));
        }
        chomp;
        my @f = split /\t/, $_, -1;
        for my $i (0, 1) {
            next unless defined $f[$i];
            $f[$i] = join "/", map {
                my $n = $_;
                if ($n !~ /\A\.*\z/) {
                    $n =~ s/([\x01-\x1f"*:<>?\\|])/$sfm{$1}/g;
                    $n =~ s/ \z/pu(0x28)/e or $n =~ s/\.\z/pu(0x29)/e;
                }
                $n
            } split m{/}, $f[$i], -1;
        }
        print join("\t", @f), "\n"'
}

# The device path an area-relative directory lands in. A file sitting directly in
# the area root has no directory part and is spelled "." by the manifest, so one
# code path covers both that and a nested album.
adb_remote_dir() {
    if [[ $1 == . ]]; then
        printf '%s' "$DEVICE_DIR"
    else
        printf '%s/%s' "$DEVICE_DIR" "$1"
    fi
}

# `stat`'s "size mtime path" turned into the manifest's four columns — the
# area-relative directory, the file, the size in bytes, the modification time
# in seconds since the epoch. One copy of it, because
# both sides are compared field by field and a formatter written twice can
# disagree with itself.
#
# SPLIT INTO DIRECTORY AND FILE RATHER THAN LEFT AS ONE PATH, so that a
# byte-wise sort puts a directory's files together. Sorted whole, a
# SUBDIRECTORY sorts between two files of its parent whenever its name falls
# between theirs — `CD 1/` lands between `01 - …mp3` and `Folder.JPG`, because
# `0` < `C` < `F` — and the push loop then pays a second mkdir-and-push for a
# directory it had already finished, and reports it twice.
#
# A TAB separates the fields because every other plausible character occurs in
# this library's names; no file in it contains a tab.
ADB_MANIFEST_AWK='
    { size = $1 + 0; mtime = $2 + 0
      path = substr($0, index($0, " ") + 1)
      path = substr(path, index(path, " ") + 1)
      sub(/^\.\//, "", path)
      base = path; sub(/^.*\//, "", base)
      dir  = path; if (sub(/\/[^\/]*$/, "", dir) == 0) dir = "."
      printf "%s\t%s\t%d\t%d\n", dir, base, size, mtime }'

# The source side. `find .` from INSIDE the area, so the paths are relative
# without any prefix arithmetic, and sorted under LC_ALL=C so the order is by
# bytes rather than by a locale's idea of alphabetical.
#
# SPELLED THE SERVER'S WAY BEFORE ANYTHING ELSE SEES IT — precomposed by nfc,
# reserved characters re-encoded by sfm_encode — because every later step takes
# its spelling from here: the comparison with the device, the directory created
# on it, and the name the device file is given. Before the sort, so the order is
# that of the bytes actually compared.
#
# A FOURTH COLUMN KEEPS THE PATH AS THE SHARE LISTED IT, which is the one
# spelling the share is sure to open (see *Two spellings, one for each end*
# above). It rides along unread by the comparison: both manifests are matched on
# the first four columns, which the shared formatter keeps identical in shape.
# The lines pair up by position because `nfc`, the formatter and `sfm_encode`
# each turn one line into one line.
adb_manifest_source() {
    # THE SUBSHELL HAS TO SPAN `stat` AS WELL AS `find`. A `( cd … && find )`
    # alone ends at the pipe, so `stat` is handed relative paths and run in the
    # directory this script was started in — where it reports every one of them
    # as missing and the manifest comes back empty.
    ( cd "$ADB_SRC" && find "${MEDIA_FIND[@]}" | xargs -0 stat -f '%z %m %N' ) > "$ADB_TMP/src.raw"

    nfc < "$ADB_TMP/src.raw" | LC_ALL=C awk "$ADB_MANIFEST_AWK" | sfm_encode > "$ADB_TMP/src.server"
    LC_ALL=C sed 's/^[0-9]* [0-9]* //; s|^\./||' "$ADB_TMP/src.raw" > "$ADB_TMP/src.listed"
    LC_ALL=C paste "$ADB_TMP/src.server" "$ADB_TMP/src.listed" | LC_ALL=C sort > "$ADB_TMP/src.tsv"
}

# The same shape, read off the device in one round trip — `-exec … +` batches the
# paths rather than spawning a `stat` per file.
#
# THE DEVICE SIDE IS A LOOKUP TABLE, NOT A MIRROR, which is why it filters
# nothing. The only question ever asked of it is whether one source file is
# present at the right size and time, so a file the library does not have is
# never looked up. That is the right answer for a phone, where the same folder holds the
# owner's own music, a file manager's @Recycle and a player's .thumbnails —
# nothing here deletes, so nothing here has to decide what those are.
#
# `cd || exit 9` rather than trusting the remote status: an unreadable
# destination would otherwise produce an empty manifest, which reads exactly like
# a fresh device and would re-push the whole library.
#
# NOT PRECOMPOSED, unlike the source side. The question is whether the device
# LISTS the name a playlist spells — that is what a player's scan records — so a
# decomposed name must read as absent. Normalising here would file it as present
# and let the verification pass on a device whose playlists still miss it.
adb_manifest_device() {
    local rc
    rc=0
    adb shell "cd $(shq "$DEVICE_DIR") || exit 9; find . -type f -exec stat -c '%s %Y %n' {} + 2>/dev/null; exit 0" \
        </dev/null > "$ADB_TMP/dev.raw" || rc=$?
    if [[ $rc != 0 ]]; then
        fail "could not read '$DEVICE_DIR' on the device (adb exited $rc)"
    fi

    # Byte-wise for the reason given in adb_check_spelling.
    LC_ALL=C tr -d '\r' < "$ADB_TMP/dev.raw" \
        | LC_ALL=C awk "$ADB_MANIFEST_AWK" \
        | LC_ALL=C sort > "$ADB_TMP/dev.tsv"
}

# Refuse a device whose copy of the library is spelled decomposed, naming the
# folders and files to clear (see *A device already holding decomposed names is
# refused* above for why it is not repaired here).
#
# WITHOUT IT THE RUN FAILS IN THE WORST WAY. The plan matches byte for byte, so
# it files every such track as missing and pushes it; the push rewrites the
# file's name but not its folder's, the re-plan still cannot see it, and five
# attempts later the run gives up on gigabytes that were copied over themselves.
#
# ONLY THE LIBRARY'S OWN NAMES COUNT: a decomposed name is reported when its
# precomposed spelling is a file or folder the source holds — the line the device
# manifest draws — so the owner's own files, a file manager's @Recycle included,
# never block a sync. Only the outermost of a decomposed subtree is named,
# because deleting it is the whole instruction. `find` lists a folder before its
# contents, which is what lets the awk skip what lies beneath one it has named.
adb_check_spelling() {
    local rc bad
    rc=0

    adb shell "cd $(shq "$DEVICE_DIR") || exit 9; find . -mindepth 1 2>/dev/null; exit 0" \
        </dev/null > "$ADB_TMP/names.raw" || rc=$?
    if [[ $rc != 0 ]]; then
        fail "could not read '$DEVICE_DIR' on the device (adb exited $rc)"
    fi

    # Every tool that reads a device name here runs under LC_ALL=C. In a UTF-8
    # locale macOS's sed, grep, cut, tr and paste refuse a name that is not valid
    # UTF-8 — "illegal byte sequence", and under pipefail the run is over — and
    # the owner's own files in this folder are under no obligation to be valid.
    LC_ALL=C tr -d '\r' < "$ADB_TMP/names.raw" | LC_ALL=C sed 's|^\./||' > "$ADB_TMP/names.lst"
    nfc < "$ADB_TMP/names.lst" | LC_ALL=C paste "$ADB_TMP/names.lst" - > "$ADB_TMP/names.tsv"

    LC_ALL=C awk -F'\t' -v srcf="$ADB_TMP/src.tsv" '
        FILENAME == srcf {
            want[$1 == "." ? $2 : $1 "/" $2] = 1
            for (d = $1; d != "." && !(d in want); ) {
                want[d] = 1
                if (sub(/\/[^\/]*$/, "", d) == 0) d = "."
            }
            next
        }
        {
            for (up = $1; sub(/\/[^\/]*$/, "", up); ) if (up in named) next
            if ($1 != $2 && ($2 in want)) { named[$1] = 1; print $1 }
        }' "$ADB_TMP/src.tsv" "$ADB_TMP/names.tsv" > "$ADB_TMP/decomposed"

    bad="$(wc -l < "$ADB_TMP/decomposed" | tr -d ' ')"
    if [[ $bad == 0 ]]; then
        return 0
    fi

    warn "Spelled decomposed on the device, so playlists cannot reach anything in or under them:"
    head -5 "$ADB_TMP/decomposed" | LC_ALL=C sed 's/^/    /' >&2
    if [[ $bad -gt 5 ]]; then
        warn "    … and $(commify $((bad - 5))) more"
    fi
    fail "$(printf '%s\n' \
        "$(commify "$bad") library name(s) on the device are spelled decomposed, as an" \
        "     unconverted copy of the share leaves them. This cannot be repaired in place:" \
        "     delete them from $DEVICE_DIR and run this again to copy them back" \
        "     precomposed. Nothing has been copied.")"
}

# The plan: every source file the device does not hold at the same size AND the
# same modification time, each marked `new` or `updated` in a column of its own.
#
# THE TIME CATCHES WHAT THE SIZE CANNOT: a tag rewritten inside its ID3 padding.
# ReplayGain's first run does that to most of a library — measured, 9,760 of the
# 9,998 music files it changed kept their size — and a plan by size alone leaves
# the phone holding the old bytes for good, with nothing reporting it. It works
# because `adb push` gives the device copy the source's modification time
# (pinned in mt-sync-device.bats), so a copy this script pushed matches to the
# second until the server's file changes; a copy that arrived another way — a
# file manager, an MTP mount — carries a time of its own and is sent once.
# EITHER DIRECTION COUNTS, not only "the server's is newer": a file restored
# from a backup comes back with its OLDER time and different bytes.
#
# THE DEVICE FILE IS MATCHED BY FILENAME, NOT BY THE USUAL `NR == FNR`. When the
# device side is empty — a fresh phone, the exact case this exists for — awk
# never reads a line from it, so NR and FNR stay equal into the second file and
# every source file is filed as already present. The run then reports success
# having transferred nothing at all.
#
# `key in have` rather than comparing a fetched size directly, because an unset
# array element is numerically zero: a zero-byte source file would otherwise read
# as present on a device that has never seen it.
#
# THE FREE SPACE IT NEEDS IS NOT THE BYTES IT SENDS. A new file takes its whole
# size, an updated one only what it grew by, because the push replaces the old
# copy. Re-sending most of a library to a phone with less free space than that
# is the normal case after a ReplayGain run, and weighing it whole would refuse
# it. Written to a file of its own, since awk cannot set a shell variable.
adb_todo() {
    LC_ALL=C awk -F'\t' -v devf="$ADB_TMP/dev.tsv" -v needf="$ADB_TMP/need" '
        { key = $1 "\t" $2 }
        FILENAME == devf { have[key] = 1; size[key] = $3; mtime[key] = $4; next }
        {
            if (!(key in have)) {
                kind = "new"; need += $3
            } else if (size[key] != $3 || mtime[key] != $4) {
                kind = "updated"; if ($3 > size[key]) need += $3 - size[key]
            } else {
                next
            }
            printf "%s\t%s\t%s\t%s\t%s\t%s\n", $1, $2, $3, $4, kind, $5
        }
        END { printf "%d\n", need + 0 > needf }
    ' "$ADB_TMP/dev.tsv" "$ADB_TMP/src.tsv" > "$ADB_TMP/todo"

    TODO_FILES="$(wc -l < "$ADB_TMP/todo" | tr -d ' ')"
    TODO_BYTES="$(LC_ALL=C awk -F'\t' '{ b += $3 } END { printf "%d", b + 0 }' "$ADB_TMP/todo")"
    TODO_UPDATED="$(LC_ALL=C awk -F'\t' '$5 == "updated" { n++ } END { printf "%d", n + 0 }' "$ADB_TMP/todo")"
    TODO_NEED_BYTES="$(cat "$ADB_TMP/need")"
}

# A plan line as a reader recognises it. The manifest keeps the directory and the
# file apart so the sort can group them; nothing outside it wants them that way.
ADB_PATH_AWK='{ print ($1 == "." ? $2 : $1 "/" $2) }'

# One updating line, the same shape the rsync half prints and for the same
# reason: `adb push` has a per-file progress display and no notion of the whole
# job. Off a terminal it prints one line per directory instead of overwriting.
adb_progress() {
    local line pct pad
    pct=100
    if [[ $2 -gt 0 ]]; then
        pct=$(( $1 * 100 / $2 ))
    fi
    line="[$1/$2 ${pct}%] $3"
    if [[ ${#line} -gt $WIDTH ]]; then
        line="${line:0:$WIDTH}"
    fi
    if [[ -t 1 ]]; then
        pad=$((WIDTH - ${#line}))
        printf '\r%s%*s' "$line" "$pad" ""
    else
        printf '%s\n' "$line"
    fi
}

# A failure is reported on its own line above the progress display, because a run
# that pushes thirteen hundred directories and loses two has to say which two —
# the retry pass that follows would otherwise be the only evidence it happened.
adb_note_failure() {
    if [[ -t 1 ]]; then
        printf '\n'
    fi
    warn "  FAILED $1 :: $(printf '%s' "$2" | tail -1)"
}

# One `adb push` of SOURCES to DEST, a failure reported against DIR — the
# directory a reader recognises, whichever of the two calls below it came from.
adb_push_call() {
    local dir dest out
    dir="$1"
    dest="$2"
    shift 2
    if ! out="$(adb push -q "$@" "$dest" </dev/null 2>&1)"; then
        adb_note_failure "$dir" "$out"
        return 1
    fi
}

# Push the files of one area-relative directory, given as PAIRS: the name the
# device is to list (the server's spelling), then the area-relative path the
# share listed the file under.
#
# A FILE WHOSE NAME THE SERVER SPELLS DIFFERENTLY GOES ON ITS OWN, to an
# explicit device path — an accented name, or one holding a reserved character.
# `adb push` names a device file after its source's basename, and the source is
# opened by the share's spelling (see *Two spellings, one for each end*), so a
# chunk would land it decomposed, or have it refused for a `?`. Every other
# file — a plain name in an accented folder included — goes in a chunk to the
# folder, whose own spelling comes from the mkdir below. That keeps the per-file
# cost to the names that need it — measured on this library, 465 files of 14,281
# (music and audiobooks), against 620 plain names under an accented folder.
#
# THE PARENT MUST EXIST FIRST. `adb push <dir> <dest>` where <dest> is absent
# treats it as the destination for the CONTENTS — it silently drops one level,
# landing tracks in the artist folder and losing the album — and for a list of
# files a missing destination is ambiguous the other way, as a filename. Creating
# it removes the question; `|| true` because after the first run it is already
# there.
#
# CHUNKED, so one `adb push` carries a whole album in one connection instead of
# paying process start-up per track. The bound is ADB_CHUNK rather than the shell
# limit: the largest directory in this library holds 674 chapters, about 70 KB of
# command line against a 1 MB ARG_MAX, but somebody else's library is not
# measured — and the chunk is also the blast radius of a failed call.
adb_push_group() {
    local dir remote rc name src
    local -a chunk
    dir="$1"
    shift
    rc=0
    chunk=()

    remote="$(adb_remote_dir "$dir")"
    adb shell "mkdir -p $(shq "$remote")" </dev/null >/dev/null 2>&1 || true

    while [[ $# -gt 0 ]]; do
        name="$1"
        src="$ADB_SRC/$2"
        shift 2
        if [[ ${src##*/} != "$name" ]]; then
            adb_push_call "$dir" "$remote/$name" "$src" || rc=1
            continue
        fi
        chunk+=("$src")
        if [[ ${#chunk[@]} -ge $ADB_CHUNK ]]; then
            adb_push_call "$dir" "$remote/" "${chunk[@]}" || rc=1
            chunk=()
        fi
    done
    if [[ ${#chunk[@]} -gt 0 ]]; then
        adb_push_call "$dir" "$remote/" "${chunk[@]}" || rc=1
    fi

    return $rc
}

# One pass over the plan, grouped by directory. The grouping is what makes an
# interrupted run cheap: the manifests are rebuilt afterwards, so whatever landed
# is simply absent from the next plan and the worst an interrupt costs is the
# chunk in flight.
#
# READ ON FD 3, AND FEED EVERY adb CALL FROM /dev/null. adb reads stdin, so a
# loop driven by `while read` off stdin hands it the rest of the plan — the loop
# then "succeeds" after one iteration, having copied one directory out of
# thirteen hundred. The private descriptor is the structural fix; the redirect
# also stops `adb shell` waiting on a terminal that is not there.
adb_push_pass() {
    local dir base size mtime kind listed cur landed gbytes nfiles nupdated tab
    local -a files
    cur=""
    files=()
    gbytes=0
    nfiles=0
    nupdated=0
    landed=0
    tab="$(printf '\t')"

    while IFS="$tab" read -r dir base size mtime kind listed <&3; do
        if [[ -z $base ]]; then
            continue
        fi

        if [[ -n $cur && $dir != "$cur" ]]; then
            # The counter advances on what LANDED rather than on what was
            # attempted, so a directory that failed does not read as 100%
            # directly beneath the message saying it failed. Per PASS, not per
            # run: each attempt re-plans, so its own total is the only one the
            # ratio can be against.
            if adb_push_group "$cur" ${files[@]+"${files[@]}"}; then
                landed=$((landed + nfiles))
                ADB_PUSHED_FILES=$((ADB_PUSHED_FILES + nfiles))
                ADB_PUSHED_UPDATED=$((ADB_PUSHED_UPDATED + nupdated))
                ADB_PUSHED_BYTES=$((ADB_PUSHED_BYTES + gbytes))
                ADB_PUSHED_DIRS=$((ADB_PUSHED_DIRS + 1))
            fi
            adb_progress "$landed" "$TODO_FILES" "$cur"
            files=()
            gbytes=0
            nfiles=0
            nupdated=0
        fi

        cur="$dir"
        files+=("$base" "$listed")
        nfiles=$((nfiles + 1))
        if [[ $kind == updated ]]; then
            nupdated=$((nupdated + 1))
        fi
        gbytes=$((gbytes + size))
    done 3< "$ADB_TMP/todo"

    if [[ -n $cur ]]; then
        if adb_push_group "$cur" ${files[@]+"${files[@]}"}; then
            landed=$((landed + nfiles))
            ADB_PUSHED_FILES=$((ADB_PUSHED_FILES + nfiles))
            ADB_PUSHED_UPDATED=$((ADB_PUSHED_UPDATED + nupdated))
            ADB_PUSHED_BYTES=$((ADB_PUSHED_BYTES + gbytes))
            ADB_PUSHED_DIRS=$((ADB_PUSHED_DIRS + 1))
        fi
        adb_progress "$landed" "$TODO_FILES" "$cur"
    fi

    if [[ -t 1 ]]; then
        printf '\n'
    fi
}

# The whole adb run: resolve both ends, refuse what does not apply, plan, push
# with retries, verify by re-planning, report.
run_adb() {
    local attached free_kb need_kb started elapsed rate attempt backoff

    # --- Resolve both ends -------------------------------------------------
    if [[ -z $DEVICE_DIR ]]; then
        DEVICE_DIR="$DEVICE_DEFAULT"
    fi
    case "$DEVICE_DIR" in
        /*) ;;
        *)  fail "the device path must be absolute, got 'adb:$DEVICE_DIR'" ;;
    esac
    DEVICE_DIR="${DEVICE_DIR%/}"

    ADB_SRC="$LOCAL_MEDIA_ROOT/$AREA"

    # --- What this transport does not do -----------------------------------
    # --mirror IS NOT OFFERED HERE, and not for want of an `rm`. On a car stick
    # everything present is a copy of something the server still has, which is
    # the assumption --delete rests on. A phone's media folder is shared user
    # space — it already holds a file manager's @Recycle, a player's thumbnail
    # cache and whatever was ever dropped there — so the same flag would mean
    # "delete anything I did not send". The phone is also deliberately carrying
    # only as much of the library as fits, which makes "extraneous" a question
    # this script cannot answer from the source alone.
    if [[ $MIRROR == 1 ]]; then
        fail "--mirror is a disk-only option: nothing in a phone's media folder is safe to call extraneous"
    fi
    # --yes answers --mirror's question, which a phone sync never asks — accepted
    # here it would be the inert flag parse_args refuses `--prod` for being.
    if [[ $YES == 1 ]]; then
        fail "--yes answers --mirror's question, and a phone sync never asks it"
    fi

    # An rsync flag would be accepted by the parser above and then do nothing,
    # which is precisely the failure parse_args refuses for `mt sync … --prod`.
    if [[ ${#PASSTHROUGH[@]} -gt 0 ]]; then
        fail "'${PASSTHROUGH[*]}' is for rsync and means nothing over adb"
    fi

    # --- Guards ------------------------------------------------------------
    if [[ ! -d $ADB_SRC ]]; then
        fail "$(printf '%s\n' \
            "the library is not readable at '$ADB_SRC'." \
            "     adb copies from a LOCAL path, so this half needs the server's media share" \
            "     mounted — or LOCAL_MEDIA_ROOT, at the top of mt-sync.sh, set to where it is.")"
    fi

    if ! command -v adb >/dev/null 2>&1; then
        fail "adb is not in PATH (brew install --cask android-platform-tools)"
    fi

    # Asked up front rather than discovered mid-pipeline, where a missing module
    # would empty the source manifest and read as an empty library. macOS ships
    # both; a stripped-down system might not.
    if ! perl -MUnicode::Normalize -MEncode -e 1 >/dev/null 2>&1; then
        fail "perl with Unicode::Normalize is needed to spell names the way the server does (see nfc)"
    fi

    # Counted from the status column rather than from the line count: a device
    # that has not had this host authorised is listed as `unauthorized`, and
    # treating it as attached means failing later with a push error instead of
    # naming the dialog waiting on the phone's screen.
    attached="$(adb devices | awk 'NR > 1 && $2 == "device" { n++ } END { print n + 0 }')"
    if [[ $attached == 0 ]]; then
        fail "$(printf '%s\n' \
            "no device is ready. Check the cable, that USB debugging is on, and that" \
            "     this host is authorised — \`adb devices\` reports 'unauthorized' until" \
            "     the dialog on the phone is accepted.")"
    fi
    if [[ $attached -gt 1 && -z ${ANDROID_SERIAL:-} ]]; then
        fail "$attached devices are attached — name one in ANDROID_SERIAL (see \`adb devices\`)"
    fi

    # The directory is never created, for the same reason the disk half never
    # creates its destination: a mistyped path does not exist, and 86 GB in
    # /storage/emulated/0/Musik is a mistake nothing else would ever report.
    # Asked for by echoing rather than by the remote exit status, which older adb
    # builds do not forward at all.
    if [[ "$(adb shell "test -d $(shq "$DEVICE_DIR") && echo yes" </dev/null | tr -d '\r\n')" != yes ]]; then
        fail "$(printf '%s\n' \
            "'$DEVICE_DIR' does not exist on the device." \
            "     If that is really where it should go:" \
            "       adb shell mkdir -p $(shq "$DEVICE_DIR")")"
    fi

    ADB_TMP="$(mktemp -d -t mt-sync-adb)"
    trap 'rm -rf -- "${ADB_TMP:-}"' EXIT
    trap 'printf "\n"; exit 130' INT TERM HUP

    # --- The plan ----------------------------------------------------------
    note "Planning: $ADB_SRC -> adb:$DEVICE_DIR"

    # The spelling check needs the source manifest, and comes before the device
    # manifest so a refusal costs one listing rather than two.
    build_media_find
    adb_manifest_source
    adb_check_spelling
    adb_manifest_device
    adb_todo

    # How many of them replace a copy already on the device, because that is the
    # number a reader checks the plan against: new files are what they added,
    # replacements are what changed underneath the phone.
    if [[ $TODO_FILES == 0 ]]; then
        note "0 file(s) to copy, 0 B"
    else
        note "$(commify "$TODO_FILES") file(s) to copy, $(human_bytes "$TODO_BYTES") — $(commify "$TODO_UPDATED") of them replace a changed copy"
    fi

    if [[ $DRY == 1 ]]; then
        LC_ALL=C awk -F'\t' "$ADB_PATH_AWK" "$ADB_TMP/todo"
        exit 0
    fi

    if [[ $TODO_FILES == 0 ]]; then
        note "Nothing to do — the device already has this area."
        exit 0
    fi

    # FREE SPACE IS CHECKED BEFORE A BYTE MOVES, because the phone deliberately
    # does not hold everything: a run that fills the device and then fails on
    # file nine thousand reports a push error, which reads like a cable fault.
    # `-k` matters — without it toybox answers in human units, which cannot be
    # compared arithmetically. A `df` that cannot be parsed is not fatal; it only
    # means the run finds out the slow way.
    free_kb="$(adb shell "df -k $(shq "$DEVICE_DIR")" </dev/null | tr -d '\r' \
        | awk 'NR > 1 && NF >= 4 { print $4; exit }')"
    need_kb=$(( (TODO_NEED_BYTES + 1023) / 1024 ))
    if [[ ${free_kb:-} =~ ^[0-9]+$ && $need_kb -gt $free_kb ]]; then
        fail "$(printf '%s\n' \
            "this needs $(human_bytes "$TODO_NEED_BYTES") more and the device has $(human_bytes $((free_kb * 1024))) free." \
            "     Nothing has been copied — free space on the phone, or send less of the library.")"
    fi

    # --- Transfer, verifying by re-planning --------------------------------
    started="$SECONDS"
    ADB_PUSHED_FILES=0
    ADB_PUSHED_UPDATED=0
    ADB_PUSHED_DIRS=0
    ADB_PUSHED_BYTES=0

    attempt=1
    while :; do
        if [[ $attempt -gt 1 ]]; then
            note "Attempt $attempt of $MAX_ATTEMPTS — $(commify "$TODO_FILES") file(s) still missing"
        fi

        adb_push_pass

        # THE VERIFICATION IS THE NEXT PLAN. Both manifests are read again and
        # the diff recomputed, so the loop can only end once every file the
        # library holds is on the device at the right size and time. That is a
        # stronger claim than "no push reported an error", which a truncated
        # file or a dropped directory level both satisfy — and it is why this does not
        # compare totals instead: the device's folder holds the owner's own
        # files, so equal sums would be the wrong question and an unequal one
        # the wrong alarm.
        adb_manifest_device
        adb_todo

        if [[ $TODO_FILES == 0 ]]; then
            break
        fi

        if [[ $attempt -ge $MAX_ATTEMPTS ]]; then
            warn ""
            LC_ALL=C awk -F'\t' "NR <= 5 $ADB_PATH_AWK" "$ADB_TMP/todo" | sed 's/^/    /' >&2
            if [[ $TODO_FILES -gt 5 ]]; then
                warn "    … and $(commify $((TODO_FILES - 5))) more"
            fi
            fail "$(commify "$TODO_FILES") file(s) are still not on the device after $attempt attempt(s) — re-run to continue where this stopped"
        fi

        backoff=$((attempt * 5))
        if [[ $backoff -gt 30 ]]; then
            backoff=30
        fi
        warn "$(commify "$TODO_FILES") file(s) did not land — retrying in ${backoff}s"
        sleep "$backoff"
        attempt=$((attempt + 1))
    done

    # --- Finish ------------------------------------------------------------
    elapsed=$((SECONDS - started))

    rate=""
    if [[ $elapsed -gt 0 && ${ADB_PUSHED_BYTES:-0} -gt 0 ]]; then
        rate="  at $(human_bytes $((ADB_PUSHED_BYTES / elapsed)))/s"
    fi

    printf '\n'
    note "  $AREA → adb:$DEVICE_DIR"
    printf '  %s\n' "$RULE"
    printf '  %-18s %12s\n' "new files"     "$(commify $((ADB_PUSHED_FILES - ADB_PUSHED_UPDATED)))"
    printf '  %-18s %12s\n' "updated"       "$(commify "$ADB_PUSHED_UPDATED")"
    printf '  %-18s %12s\n' "directories"   "$(commify "$ADB_PUSHED_DIRS")"
    printf '  %-18s %12s%s\n' "transferred" "$(human_bytes "${ADB_PUSHED_BYTES:-0}")" "$rate"
    printf '  %-18s %12s\n' "elapsed"       "$(printf '%dm %02ds' $((elapsed / 60)) $((elapsed % 60)))"
    printf '  %s\n' "$RULE"
    printf '  %-18s %12s\n' "on device now" "$(commify "$(wc -l < "$ADB_TMP/dev.tsv" | tr -d ' ')")"
    printf '\n'

    # NOTHING ON ANDROID INDEXES A FILE THAT ARRIVED OVER adb. MediaStore learns
    # about a file because the framework tells it when an app writes one; a push
    # goes round that entirely, so the tracks are on the disk and invisible to
    # every player until something rescans. There is no shell command for it
    # worth relying on — a current Pixel has no `cmd media` service at all — so
    # the honest instruction is the one the player itself offers.
    warn "Rescan in your player — nothing on Android indexes a file that arrived over adb."
    # An export preset carries one prefix per area, because a stored path is
    # relative to its own area's root: the music folder is the prefix for songs
    # (and where the playlists themselves go), the audiobooks folder the one for
    # chapters.
    if [[ $AREA == audiobooks ]]; then
        warn "Use $DEVICE_DIR as the export preset's audiobook path prefix, so exported playlists find these chapters."
    else
        warn "Exported .m3u playlists go in $DEVICE_DIR, with that same path as the export preset's music path prefix."
    fi
}

# ---------------------------------------------------------------------------
# Transport: disk — rsync over ssh, straight from the server
# ---------------------------------------------------------------------------
#
# DAYLIGHT SAVING ON A DISK THAT KEEPS LOCAL TIME. FAT stores a modification time
# as a wall-clock reading with no zone, and macOS converts it with the UTC offset
# in force NOW rather than the one in force when the file was written. So once
# the clocks change, every file written in the other season reads exactly an hour
# off — same bytes, same size — and rsync, which compares times to within
# MODIFY_WINDOW, re-sends the whole area to change nothing but timestamps.
# Measured on this collection after the change to winter time: every file on the
# stick 3,600 s late, and a plan of 11,104 files to copy for an 87 GB area that
# had not changed. It flips back in spring, so whichever season a disk was filled
# in, the other one re-sends it.
#
# rsync cannot be told about it. --modify-window=3601 absorbs the shift, and with
# it any same-size re-tag made within an hour or two of the copy already on the
# disk — and a tag edit very often keeps the size, because ID3v2 pads. So the disk
# is corrected instead: a file whose size matches the server's and whose time is
# off by EXACTLY the zone's shift, to within the window, gets the server's time
# written onto it. A real edit is off by whatever it is off by; landing on the
# shift to the second is not something a library does by accident. Re-stamping is
# one metadata write per file — seconds for the whole area, against hours.
#
# Measured per file rather than probed per volume, because one disk holds both
# kinds: files written in each season, of which only the other season's are off.
# On a filesystem that stores UTC (APFS, exFAT) nothing matches, and the cost is
# one listing.

# The size of this zone's daylight-saving shift in seconds — the difference
# between its UTC offsets in mid-January and mid-July, so a southern-hemisphere
# zone answers the same — or 0 where the clocks never change, which lets a run
# skip the server listing altogether. Not assumed to be an hour: Lord Howe Island
# moves by thirty minutes.
dst_shift() {
    perl -MTime::Local=timegm -e '
        my $year = (localtime)[5] + 1900;
        my @offset = map {
            my $t = timegm(0, 0, 12, 15, $_, $year);
            timegm((localtime $t)[0 .. 5]) - $t
        } 0, 6;
        print abs($offset[1] - $offset[0]);'
}

# One record per carried file on the server — "mtime<TAB>size<TAB>path", NUL-
# terminated, the path relative to the area — for restamp_shifted to compare.
#
# Filtered by MEDIA_FIND, so it names exactly what rsync's rules carry: a file the
# filter excludes is not this script's business even when the disk holds one by
# the same name. Stat'd by Perl rather than `find -printf` or `stat -c`, because
# the same command runs on the server's GNU tools and, in the test suite, on this
# Mac's BSD ones; Perl is in Debian's essential set, so the server has it. Every
# word is quoted for the remote shell, which re-splits the command line — two junk
# globs hold spaces and one a `$`.
server_listing() {
    local cmd word
    build_media_find
    cmd="cd $(shq "$SRC") && find"
    for word in "${MEDIA_FIND[@]}"; do
        cmd+=" $(shq "$word")"
    done
    cmd+=" | perl -0ne $(shq 'chomp; my @s = lstat or next; s{^\./}{}; print "$s[9]\t$s[7]\t$_\0"')"
    # Unquoted on purpose: REMOTE_SHELL is a command followed by its options.
    # shellcheck disable=SC2086
    $REMOTE_SHELL -o ConnectTimeout="$CONNECT_TIMEOUT" "$HOST" "$cmd"
}

# Reads server_listing on stdin and writes the server's time onto every file under
# the directory $1 (with its trailing slash) that has the server's size and a time
# off by exactly $2 seconds, either way, to within MODIFY_WINDOW — see *Daylight
# saving* above. With $3 = 1, a dry run, it only counts them. Prints
# "matched refused": how many files were off by the shift, and how many of those
# the volume would not re-stamp — rsync copies those, exactly as it would have.
#
# A file the disk lacks, or holds at another size, is left alone: it is the plan's
# to send, and agreeing its time would hide it from the plan. The path arrives
# precomposed, the server's spelling, and still finds a file FAT stores
# decomposed, because a lookup — unlike a listing — ignores the difference.
restamp_shifted() {
    perl -e '
        my ($root, $shift, $window, $dry) = @ARGV;
        local $/ = "\0";
        my ($matched, $refused) = (0, 0);
        while (my $record = <STDIN>) {
            chomp $record;
            my ($mtime, $size, $path) = split /\t/, $record, 3;
            next unless defined $path && length $path;
            my @st = lstat "$root$path" or next;
            next unless -f _ && $st[7] == $size;
            next unless abs(abs($st[9] - $mtime) - $shift) <= $window;
            $matched++;
            next if $dry;
            next if utime $st[8], $mtime, "$root$path";
            $refused++;
            warn "could not re-stamp $path: $!\n";
        }
        print "$matched $refused\n";' "$1" "$2" "$MODIFY_WINDOW" "$3"
}

# --- AppleDouble sidecars --------------------------------------------------
# macOS stamps a file it creates with an extended attribute (today
# `com.apple.provenance`, with an empty value), and FAT cannot store extended
# attributes — so the volume driver spills each one into a 4 KB `._<name>`
# AppleDouble file beside the real one. The library's own files carry no xattrs
# at all; these are made HERE, on the way in, which is why the `._*` exclude
# above cannot prevent them. Left alone, a ten-thousand-file library arrives
# with ten thousand phantom 4 KB files, and a head unit lists them as tracks.
# Writing a file's time is enough to earn one, so restamp_shifted leaves a
# sidecar beside every file it corrects, exactly as a copy would.
#
# Deleted rather than merged. `dot_clean` is the sanctioned tool for this and it
# does not finish the job on FAT — measured on two files: it merged one sidecar,
# left the other and the directory's own behind, and restored the attribute it
# had just merged, which spills straight back.
#
# DELETING THE SIDECAR IS THE WHOLE JOB — there is no attribute left to clear
# afterwards, because on FAT the sidecar IS where the attribute is stored.
# Measured: delete the sidecars and `xattr -l` on the file it belonged to comes
# back empty. An `xattr -rc` pass over the tree therefore removes nothing that
# the delete has not already removed, and on a real library it is not merely
# redundant but ruinous — over twelve thousand entries it runs for minutes, a
# syscall at a time, while the run appears to have hung.
#
# Scoped to sidecars that EXIST, so a destination on a filesystem which stores
# extended attributes natively (an external APFS disk) is left alone: no
# sidecars means the volume is not spilling, so there is nothing here to fix.
#
# They come back on EVERY run, not only the first. rsync re-stamps directory
# times whenever it walks the tree, so a pass that transfers nothing still leaves
# a sidecar beside each of ~1,300 directories — which is why this is the last
# thing a run does rather than something the first run gets out of the way.
#
# A FUNCTION, AND ALSO A TRAP, because the sweep is the last thing a run does
# and an abandoned run is the likeliest kind: interrupting a two-hour copy would
# otherwise leave thousands of phantom files on a disk somebody is about to
# unplug and drive away with. The partial directory is deliberately NOT touched
# here — on an interrupt it holds the file that was in flight, which is the whole
# point of keeping it.
#
# IT CHECKS RATHER THAN TRUSTS. The count is re-read after each pass, and the
# pass repeated, because "I deleted 12,319 files" and "there are now none" are
# different claims and only the second one is what the disk goes into the car
# with. SWEPT carries the honest number to the summary.
SWEPT=0
sweep_sidecars() {
    local before after pass
    # A dry run must leave the disk exactly as it found it. The EXIT trap fires
    # on `-n` too, and sweeping there would make a command whose whole purpose is
    # to change nothing quietly delete files.
    if [[ ${DRY:-0} == 1 ]]; then
        return 0
    fi

    before="$(sidecar_count)"
    [[ ${before:-0} -gt 0 ]] || return 0

    for pass in 1 2 3; do
        find "$TARGET" -name '._*' -type f -delete 2>/dev/null || true
        after="$(sidecar_count)"
        [[ ${after:-0} -gt 0 ]] || break
    done

    SWEPT=$((before - after))
    if [[ ${after:-0} -gt 0 ]]; then
        warn "$(commify "$after") AppleDouble sidecar(s) survived three sweeps — the volume is still spilling them."
    fi
}

# Counted in one place, because the sweep compares two readings of it and a
# predicate written twice can disagree with itself. A directory's sidecar is a
# regular file too, which is why -type f does not miss it.
#
# THE `|| true` INSIDE THE GROUP IS LOAD-BEARING. A volume macOS has indexed or
# trashed on holds `.Spotlight-V100` and `.Trashes`, which refuse to be read
# ("Operation not permitted"), so find walks everything else and then exits 1.
# Under pipefail that is the pipeline's status, and under `set -e` the assignment
# reading this count ends the run on the spot — silently, the message having gone
# to /dev/null, and before one sidecar is deleted: from the EXIT trap, and from
# the call before the summary, taking the summary with it. Measured on a stick
# macOS had indexed: 12,539 sidecars left by runs that each reported nothing. A
# sidecar in a folder that cannot be read cannot be deleted from here either, so
# counting what can be reached is the right answer and not a workaround.
sidecar_count() {
    { find "$TARGET" -name '._*' -type f 2>/dev/null || true; } | wc -l | tr -d ' '
}

# The whole disk run: guards, plan, sidecar sweep, transfer with retries,
# summary. Most of its helpers are defined inside it, where they are used; the
# re-stamp and the sweep sit above it so the test suite can call them. Like the
# adb half it is a function so that sourcing this file defines it without
# running it.
run_disk() {
    # Only this transport needs a server to talk to, and the server is `mt`'s
    # HOST — checked here rather than by `mt` before it dispatches, so a phone
    # sync, which never opens an ssh connection, works on a copy whose HOST is
    # still the placeholder. Empty as well as unedited: sourced on its own (the
    # test suite) the variable is simply not set.
    #
    # `if`, not `[[ … ]] && fail`: under `set -e` that idiom exits the script when
    # the condition is FALSE, i.e. it would abort on every correctly-edited copy.
    if [[ -z ${HOST:-} || $HOST == *"<your-server>"* ]]; then
        fail "edit HOST at the top of mt before syncing to a disk"
    fi

    # --- Destination guards ----------------------------------------------------
    # The expensive mistake this script can make is writing 86 GB onto the boot
    # disk because a volume name was mistyped, so both halves of that are refused:
    # the directory is never created (a typo does not exist, so it fails), and it
    # must not live on the same filesystem as `/`. Device numbers rather than
    # parsing `df`, whose mount-point column cannot be split safely when a volume
    # name contains a space.

    if [[ ! -d $DEST ]]; then
        fail "destination '$DEST' is not a directory — is the disk mounted? (create the folder yourself if it should exist)"
    fi

    DEST_DEV="$(stat -f %d "$DEST")"
    ROOT_DEV="$(stat -f %d /)"

    if [[ $DEST_DEV == "$ROOT_DEV" ]]; then
        fail "destination '$DEST' is on the boot volume — this writes to removable media only"
    fi

    if [[ ! -w $DEST ]]; then
        fail "destination '$DEST' is not writable (mounted read-only?)"
    fi

    # --mirror DELETES, so it is allowed onto a local disk only. The library's own
    # Samba share is very likely mounted on this same machine — that is what the
    # app's .m3u path prefix points at — and `mt sync audiobooks /Volumes/<share>/music/
    # --mirror` would faithfully delete the entire music collection off the server.
    # A local block device is the one kind of destination where everything present
    # is a copy of something the server still has, which is the assumption --delete
    # rests on.
    #
    # Read from `df`'s FIRST field rather than its mount-point column: a device path
    # never contains a space, so awk can split it safely, while a volume name
    # frequently does. Local disks are /dev/…; smbfs, nfs and disk images are not.
    if [[ $MIRROR == 1 ]]; then
        DEST_FS="$(df "$DEST" | awk 'NR==2 {print $1}')"
        case "$DEST_FS" in
            /dev/*) ;;
            *) fail "--mirror needs a local disk, but '$DEST' is on '$DEST_FS' — refusing to delete over a network mount" ;;
        esac
    fi

    # The mount point the destination sits on, which is not the destination itself
    # whenever a subfolder was given — and `diskutil eject` wants the volume, so
    # telling someone to eject `/Volumes/DISK/Books/` hands them a command that
    # fails.
    #
    # Found by walking up while the device number stays the same: the first parent on
    # a DIFFERENT device is outside the volume, so the child was its root. Device
    # numbers rather than `df`'s mount-point column, which cannot be split when a
    # volume name contains a space — the same reason the guards above read `stat`.
    # The depth bound is a backstop; the boot volume is already refused, so the walk
    # cannot reach `/`, where `..` is itself and the loop would not end.
    volume_root() {
        local d hops
        d="${1%/}"
        for hops in 1 2 3 4 5 6 7 8 9 10; do
            if [[ "$(stat -f %d "$d" 2>/dev/null || echo x)" != "$(stat -f %d "$d/.." 2>/dev/null || echo y)" ]]; then
                printf '%s' "$d"
                return 0
            fi
            d="$(dirname "$d")"
            [[ $d == / ]] && break
        done
        printf '%s' "${1%/}"
    }

    # Does this filesystem hand back the filename it was given, byte for byte?
    #
    # One probe file named with a PRECOMPOSED é (C3 A9), then the directory is read
    # back: a filesystem that preserves the form returns those bytes, one that
    # decomposes returns `e` followed by a combining accent (65 CC 81) and the test
    # fails. Written and removed in the destination itself, because the answer is a
    # property of that volume rather than of the platform — the same Mac preserves on
    # APFS and decomposes on FAT.
    preserves_name_form() {
        local nfc probe found
        nfc="$(printf 'caf\303\251')"
        probe="$TARGET.mt-sync-probe-$nfc"

        : > "$probe" 2>/dev/null || return 0   # cannot probe: do not block on it
        found="$(find "$TARGET" -maxdepth 1 -name '.mt-sync-probe-*' -print 2>/dev/null | head -1)"
        rm -f "$probe" 2>/dev/null || true

        [[ $found == *"$nfc"* ]]
    }

    # --- Build the rsync argument list -----------------------------------------
    # -rt, NOT -a. FAT32 and exFAT have no ownership, permissions or symlinks, so
    # -a asks for four things the filesystem cannot store. Nothing needs subtracting
    # afterwards, which is just as well: the openrsync that ships with macOS has no
    # --no-perms / --no-owner / --no-group at all.
    #
    # --modify-window=1 is the one flag whose absence is silent and expensive: FAT
    # stores modification times at two-second granularity, so without it every file
    # looks changed on every run and the whole area is re-sent each time. It is NOT
    # what absorbs the hour a change of clocks puts on a FAT disk; restamp_shifted
    # does that, before the plan.
    #
    # --whole-file BECAUSE THE DISK, NOT THE WIRE, IS THE SLOW END. rsync's delta
    # algorithm saves network bytes by reading the old copy back off the
    # destination and rebuilding the file from it beside the old one: the right
    # trade over a slow link, the wrong one into a USB stick on a LAN, where
    # reading and rebuilding cost far more than sending the file again. Measured,
    # re-sending a library whose tags had changed inside their padding onto the
    # same FAT stick over gigabit: 2 MB/s by delta, 34 MB/s whole. It is the case
    # the rsync manual names for this flag.

    RSYNC_ARGS=(
        -rt
        --whole-file
        --modify-window="$MODIFY_WINDOW"
        --partial
        --partial-dir="$PARTIAL_DIR"
        --timeout="$IO_TIMEOUT"
        --contimeout="$CONNECT_TIMEOUT"
        --itemize-changes
        --stats
        -e "$REMOTE_SHELL"
        --exclude="$PARTIAL_DIR/"
    )

    for glob in "${JUNK_GLOBS[@]}"; do
        RSYNC_ARGS+=(--exclude="$glob")
    done

    if [[ $ALL == 0 ]]; then
        # Filter-rule ordering, and it only works in this order: keep every
        # directory so the walk can descend, keep the media, drop the rest.
        # --prune-empty-dirs then stops a folder that held nothing but a
        # spreadsheet from being created on the disk.
        RSYNC_ARGS+=(--include='*/')
        for glob in "${MEDIA_GLOBS[@]}"; do
            RSYNC_ARGS+=(--include="$glob")
        done
        RSYNC_ARGS+=(--exclude='*' --prune-empty-dirs)
    fi

    RSYNC_ARGS+=(${PASSTHROUGH[@]+"${PASSTHROUGH[@]}"})

    # --delete only, never --delete-excluded: excluded means "not my business",
    # and on a shared stick that covers the owner's own files. It would also
    # delete the partial directory mid-transfer.
    #
    # Kept apart from RSYNC_ARGS because the plan and the real run pass it
    # differently: the plan asks for every deletion, to count them, while each
    # real attempt passes it with a cap, or not at all (see the transfer loop).
    DELETE_ARGS=()
    if [[ $MIRROR == 1 ]]; then
        DELETE_ARGS=(--delete)
    fi

    # A trailing slash on both sides: copy the CONTENTS of the area into the
    # destination, rather than nesting an "music" directory inside it.
    #
    # No quoting needed for these two paths, but know why: rsync hands the remote
    # path to a shell on the far side, and openrsync has no --protect-args to stop
    # that. An area root has no spaces in it; a sub-path would (this library is full
    # of them) and would arrive re-split into two nonexistent paths.
    SOURCE="$HOST:$SRC/"
    TARGET="${DEST%/}/"

    # AND THE FILESYSTEM MUST GIVE BACK THE NAME IT WAS GIVEN. macOS writes a
    # filename to FAT in decomposed form — `é` becomes `e` plus a combining
    # accent — while the server stores whatever the tagger wrote, here
    # precomposed. Lookups are normalisation-insensitive, so TRANSFERS are
    # unaffected and stay idempotent; a directory LISTING is not, so rsync reads
    # back a name that is not in its send list and calls a correctly-copied file
    # extraneous. Measured on this collection: 0 files to copy and 553 to delete,
    # every one of them an accented title that is present and playable. A mirror
    # would delete them and re-copy them on every run, for ever.
    #
    # So the property is PROBED rather than assumed — write one precomposed name,
    # read the directory back, see which form returns — because it belongs to the
    # filesystem and not to any list of filesystems this script could keep. This
    # refuses rather than asking: 553 deletions of good files is not something a
    # yes/no prompt should be able to wave through, and dropping --mirror loses
    # nothing but the deletions.
    if [[ $MIRROR == 1 ]] && ! preserves_name_form; then
        fail "$(printf '%s\n' \
            "--mirror is unsafe here: $DEST normalises filenames, so rsync reads back" \
            "     a different spelling than it sent and treats every accented title as" \
            "     extraneous. Re-run without --mirror; the copy itself is unaffected.")"
    fi

    # --- AppleDouble sidecars --------------------------------------------------
    # sweep_sidecars, above run_disk, removes what the volume spills. It runs from
    # the EXIT trap armed below, and once more before the summary.

    # --- The plan --------------------------------------------------------------
    # A dry run first, for three things at once: the file count that makes a
    # progress display possible (openrsync has no --info=progress2), the deletion
    # count, and a rehearsal that costs one file-list walk and no writes.

    PLAN="$(mktemp -t mt-sync-plan)"

    # THE SWEEP HANGS OFF `EXIT`, NOT OFF THE SUCCESS PATH. A call after the transfer
    # loop looks equivalent and is not: `fail` exits, so a run that gives up after
    # its retries — or hits a usage error, or trips `set -e` — would skip it and
    # leave every sidecar it made on the disk. `EXIT` fires on every path out of
    # here, including the two early exits just below, so the disk is always left fit
    # to unplug. Armed only now, once the destination is validated: it reads $TARGET,
    # and nothing before this point has written anything to sweep.
    #
    # The signal trap therefore does nothing but exit — `exit` runs the EXIT trap, so
    # the sweep still happens on Ctrl-C, in one place rather than two. HUP is in the
    # list because closing the terminal on a two-hour copy is not an unusual way for
    # one to end. `${VAR:-}` because COUNT_FILE does not exist yet when an early
    # exit fires this, and `set -u` would abort inside the trap.
    trap 'rm -f -- "${PLAN:-}" "${COUNT_FILE:-}"; sweep_sidecars' EXIT
    trap 'printf "\n"; exit 130' INT TERM HUP

    note "Planning: $SOURCE -> $TARGET"

    # --- Daylight saving -------------------------------------------------------
    # Before the plan, so the plan counts only what actually differs (see
    # *Daylight saving on a disk that keeps local time* above run_disk). A dry run
    # must leave the disk as it found it, so there the files are only counted and
    # the plan still lists them — said in so many words, or a dry run in November
    # reads as an 87 GB job.
    RESTAMPED=0
    shift_seconds="$(dst_shift)"
    if [[ $shift_seconds -gt 0 ]]; then
        if ! restamp="$(server_listing | restamp_shifted "$TARGET" "$shift_seconds" "$DRY")"; then
            fail "could not list the server's files — is '$HOST' reachable?"
        fi
        read -r shifted refused <<< "$restamp"

        span="an hour"
        if [[ $shift_seconds != 3600 ]]; then
            span="$((shift_seconds / 60)) minutes"
        fi

        if [[ $shifted -gt 0 && $DRY == 1 ]]; then
            note "$(commify "$shifted") file(s) read exactly $span off the server's time — a daylight-saving shift, not a change."
            note "A real run re-stamps them instead of copying them; the plan below still counts them."
        elif [[ $shifted -gt 0 ]]; then
            RESTAMPED=$((shifted - refused))
            note "Re-stamped $(commify "$RESTAMPED") file(s) that read exactly $span off the server's time — a daylight-saving shift, not a change"
            if [[ $refused -gt 0 ]]; then
                warn "$(commify "$refused") file(s) could not be re-stamped and will be copied instead"
            fi
        fi
    fi

    if ! rsync -n "${RSYNC_ARGS[@]}" ${DELETE_ARGS[@]+"${DELETE_ARGS[@]}"} "$SOURCE" "$TARGET" > "$PLAN" 2>&1; then
        cat "$PLAN" >&2
        fail "could not read the plan — is '$HOST' reachable?"
    fi

    # grep -c on an empty match exits 1, which `set -e` would take as fatal; `|| true`
    # keeps a legitimate zero.
    TO_SEND="$(grep -c '^>f' "$PLAN" || true)"
    TO_DELETE="$(grep -c '^\*deleting' "$PLAN" || true)"

    note "$TO_SEND file(s) to copy, $TO_DELETE to delete"

    if [[ $DRY == 1 ]]; then
        cat "$PLAN"
        exit 0
    fi

    if [[ $TO_SEND == 0 && $TO_DELETE == 0 ]]; then
        note "Nothing to do — the disk already matches the library."
        exit 0
    fi

    # Deleting from the destination is confirmed, but NOT with the typed-word
    # ceremony `mt` demands of a production migration, because the stakes are not
    # comparable: everything on this disk is a copy of something the server still
    # has, and a wrong answer costs a re-run rather than data. The question exists
    # so a --mirror that would empty the disk cannot pass unnoticed.
    #
    # WITHOUT A TERMINAL THE ANSWER IS NO, unless --yes gave it in advance. A run
    # from launchd, over `ssh <mac> mt sync …` or with stdin from /dev/null has
    # nobody to ask, and going ahead unasked is exactly the unnoticed --mirror the
    # question exists for. --yes agrees to the plan listed here and to nothing
    # more: the real run is capped at that many deletions (see the transfer loop).
    if [[ $TO_DELETE -gt 0 ]]; then
        warn ""
        warn "  --mirror will DELETE $TO_DELETE file(s) from $TARGET"
        grep '^\*deleting' "$PLAN" | head -5 | sed 's/^/    /' >&2
        if [[ $TO_DELETE -gt 5 ]]; then
            warn "    … and $((TO_DELETE - 5)) more"
        fi
        warn ""
        if [[ $YES == 1 ]]; then
            note "--yes: going ahead without asking"
        elif [[ -t 0 ]]; then
            printf 'Continue? [y/N] '
            reply=""
            read -r reply < /dev/tty || fail "no terminal to confirm on; aborted"
            case "$reply" in
                y|Y|yes|YES) ;;
                *) fail "aborted" ;;
            esac
        else
            fail "$(printf '%s\n' \
                "no terminal to ask before deleting $TO_DELETE file(s); nothing was copied or deleted." \
                "     Re-run with --yes to agree in advance — it deletes at most what this plan lists.")"
        fi
    fi

    # --- Progress --------------------------------------------------------------
    # openrsync has --progress, but it reports per FILE — ten thousand little
    # percentages and no idea how far through the job you are. The dry run above
    # already counted the work, so the real run is filtered through awk, which
    # turns each itemized line into one updating counter.
    #
    # The count is carried ACROSS attempts in a file: a retry re-sends only what is
    # missing, so its own counter starts at zero and the display would otherwise
    # jump backwards after a dropped connection.

    COUNT_FILE="$(mktemp -t mt-sync-count)"

    printf '0 0 0 0\n' > "$COUNT_FILE"

    progress_filter() {
        # LC_ALL=C, because rsync's itemized output is NOT guaranteed to be valid
        # UTF-8. It escapes some non-ASCII bytes in a filename as `\#NNN` octal and
        # passes others through raw, so a name like `Tír na mBan.mp3` reaches awk as
        # a lone 0xC3 followed by the literal text `\#255`. In a UTF-8 locale awk
        # then warns `towc: multibyte conversion failure` once per such line — it
        # keeps going and the transfer is unaffected, but on a collection with any
        # accented titles the warnings bury the progress display. Byte-oriented awk
        # never attempts the conversion. The only cost is that `length()` counts
        # bytes, so a line with multibyte characters is truncated a little early.
        #
        # The four running totals are read in and written back out, so a retry
        # continues the count instead of restarting it — see read_state.
        LC_ALL=C awk -v total="$TO_SEND" -v width="$WIDTH" -v cf="$COUNT_FILE" \
            -v tty="$([[ -t 1 ]] && echo 1 || echo 0)" \
            -v b_new="$S_NEW" -v b_upd="$S_UPD" -v b_del="$S_DEL" -v b_bytes="$S_BYTES" '
            BEGIN {
                nw = b_new + 0; up = b_upd + 0; dl = b_del + 0; by = b_bytes + 0
                blank = sprintf("%" width "s", "")
                pending = 0
            }
            # Anything not itemized (a warning, a --stats line we do not want) is
            # passed through, after a newline if a progress line is unterminated.
            function passthrough(line) {
                if (pending == 1) { printf "\n"; pending = 0 }
                print line
                fflush()
            }
            /^\*deleting/ { dl++; next }
            # Itemized lines are eleven flag characters, a space, then the path. A
            # transfer whose every attribute slot is `+` is a file that was not there
            # at all; any other flag string means it was, and something about it
            # differed. That is the whole difference between "new" and "updated", and
            # it is the only place either number comes from.
            /^[<>ch.][fdLDS.+?]/ {
                if ($0 !~ /^>f/) { next }
                if ($1 ~ /^>f\++$/) { nw++ } else { up++ }
                sent = nw + up
                path = $0
                sub(/^[^ ]+ +/, "", path)
                pct = (total > 0) ? int(sent * 100 / total) : 100
                line = sprintf("[%d/%d %d%%] %s", sent, total, pct, path)
                if (length(line) > width) { line = substr(line, 1, width) }
                if (tty == 1) {
                    printf "\r%s%s", line, substr(blank, 1, width - length(line))
                    pending = 1
                    fflush()
                } else if (sent % 200 == 0 || sent == total) {
                    print line
                    fflush()
                }
                next
            }
            # The one --stats figure the summary needs; the rest of that block is
            # swallowed rather than printed over the progress line.
            /^Total transferred file size:/ { by += $5; next }
            /^(sent |total size |Number of |Total |Unmatched |Matched |File list )/ { next }
            /^$/ { next }
            { passthrough($0) }
            END {
                if (pending == 1) { printf "\n" }
                printf("%d %d %d %d\n", nw, up, dl, by) > cf
            }
        '
    }

    # The four totals as shell variables, re-read before every attempt so the counts
    # survive a dropped connection. One file rather than four, because they are only
    # ever written together.
    read_state() {
        S_NEW=0; S_UPD=0; S_DEL=0; S_BYTES=0
        # `|| true` IS LOAD-BEARING. `read` returns non-zero when it reaches EOF
        # without its delimiter, even though it has assigned every field it found —
        # so a state file with no trailing newline sets the variables and then kills
        # the script, under `set -e`, with no message at all. The writers here do end
        # the line, and this still tolerates one that does not.
        read -r S_NEW S_UPD S_DEL S_BYTES < "$COUNT_FILE" || true
        S_NEW="${S_NEW:-0}"; S_UPD="${S_UPD:-0}"; S_DEL="${S_DEL:-0}"; S_BYTES="${S_BYTES:-0}"
    }

    # --- Transfer, with retries ------------------------------------------------
    # Exit codes that mean "the setup is wrong" are not worth retrying — a bad flag
    # or an incompatible protocol will fail identically five times. Nor is 25, the
    # --max-delete cap below being reached: the library changed since the plan, and
    # a retry would only meet the same cap. Everything else (a dropped link is 255
    # from ssh, a stall is 30/35, a socket error is 10/12) is transient by nature
    # and the next attempt picks up where this one stopped.
    fatal_code() {
        case "$1" in
            1|2|4) return 0 ;;   # syntax, protocol incompatibility, unsupported action
            25)    return 0 ;;   # --max-delete reached: more to delete than the plan showed
            *)     return 1 ;;
        esac
    }

    started="$SECONDS"
    attempt=1

    while :; do
        if [[ $attempt -gt 1 ]]; then
            # A yanked disk is the other way a transfer is interrupted, and retrying
            # into a vanished mount point would recreate it as a directory on the
            # boot volume — the very thing the guard above refuses.
            if [[ ! -d $TARGET ]] || [[ "$(stat -f %d "$TARGET" 2>/dev/null || echo none)" != "$DEST_DEV" ]]; then
                fail "the destination disk is no longer mounted at '$TARGET' — stopping"
            fi
            note "Attempt $attempt of $MAX_ATTEMPTS — resuming"
        fi

        read_state

        # NEVER MORE DELETIONS THAN THE PLAN SHOWED. The question above (or --yes)
        # agreed to the plan's deletions, so the real run is capped at that count
        # with --max-delete: a library that lost files between the plan and the run
        # cannot turn an approved "delete 3" into "delete 3,000". rsync then stops
        # deleting at the cap and exits 25, which fatal_code refuses to retry. The
        # cap counts down across attempts — what an interrupted attempt already
        # deleted comes off it, read from the same state file as the progress counts.
        #
        # With no allowance left, --delete is not passed at all: openrsync reads
        # --max-delete=0 as NO limit rather than none, so a zero cap would be the
        # one cap that caps nothing. After PASSTHROUGH, so a --max-delete typed on
        # the command line cannot raise it.
        allowance=$((TO_DELETE - S_DEL))
        RUN_ARGS=("${RSYNC_ARGS[@]}")
        if [[ $allowance -gt 0 ]]; then
            RUN_ARGS+=(${DELETE_ARGS[@]+"${DELETE_ARGS[@]}"} --max-delete="$allowance")
        fi

        # `set +e` around the pipeline: we want the code, not the trap. pipefail is
        # on, so PIPESTATUS[0] is rsync's own status rather than awk's.
        set +e
        rsync "${RUN_ARGS[@]}" "$SOURCE" "$TARGET" | progress_filter
        rc="${PIPESTATUS[0]}"
        set -e

        if [[ $rc == 0 ]]; then
            break
        fi

        if [[ $rc == 25 ]]; then
            fail "$(printf '%s\n' \
                "rsync found more to delete than the plan's $TO_DELETE and stopped there (exit 25):" \
                "     the library changed since the plan. Re-run to see the new one.")"
        fi
        if fatal_code "$rc"; then
            fail "rsync exited $rc — that is a usage or protocol error, not a dropped connection"
        fi

        if [[ $attempt -ge $MAX_ATTEMPTS ]]; then
            fail "rsync exited $rc after $attempt attempt(s); re-run to continue where it stopped"
        fi

        backoff=$((attempt * 10))
        if [[ $backoff -gt 60 ]]; then backoff=60; fi
        warn "rsync exited $rc — retrying in ${backoff}s"
        sleep "$backoff"
        attempt=$((attempt + 1))
    done

    # --- Finish ----------------------------------------------------------------
    # Only a completed run may remove the partial directory, and only while it is
    # empty — rsync empties it as each file lands, so an empty one is spent.
    find "$TARGET" -name "$PARTIAL_DIR" -type d -empty -delete 2>/dev/null || true

    # The sweep is run HERE rather than left to the EXIT trap, even though the trap
    # would do it: the summary below reports how many sidecars went, and a trap that
    # fires after the last line printed cannot be part of it. Running it twice is
    # free — the second call reads a count of zero and returns.
    sweep_sidecars

    # FAT writes sit in the page cache, and a stick pulled out of a Mac without
    # being ejected loses whatever had not landed. `sync` is not a substitute for
    # ejecting, so the summary says so rather than implying the disk is safe to pull.
    sync

    read_state
    elapsed=$((SECONDS - started))

    # The summary answers "what did that just do to my disk", which is a different
    # question from the progress line's "how far along is it". Every row is a
    # measurement the run actually took rather than a restatement of the plan: the
    # plan is what was intended, and the two differing is exactly the case worth
    # seeing.
    summary() {
        local label rate

        rate=""
        if [[ $elapsed -gt 0 && ${S_BYTES:-0} -gt 0 ]]; then
            rate="  at $(human_bytes $((S_BYTES / elapsed)))/s"
        fi

        printf '\n'
        note "  $AREA → $TARGET"
        printf '  %s\n' "$RULE"
        printf '  %-18s %12s\n' "new files"      "$(commify "$S_NEW")"
        printf '  %-18s %12s\n' "updated"        "$(commify "$S_UPD")"
        printf '  %-18s %12s\n' "re-stamped"     "$(commify "$RESTAMPED")"
        printf '  %-18s %12s\n' "deleted"        "$(commify "$S_DEL")"
        printf '  %-18s %12s\n' "sidecars swept" "$(commify "$SWEPT")"
        printf '  %-18s %12s%s\n' "transferred"  "$(human_bytes "${S_BYTES:-0}")" "$rate"
        printf '  %-18s %12s\n' "elapsed"        "$(printf '%dm %02ds' $((elapsed / 60)) $((elapsed % 60)))"
        printf '  %s\n' "$RULE"

        # `|| true` for the reason sidecar_count gives: du exits 1 over a folder it
        # cannot read, still printing the total of everything it could.
        label="$({ du -sh "$TARGET" 2>/dev/null || true; } | cut -f1 | tr -d ' ')"
        if [[ -n $label ]]; then
            printf '  %-18s %12s\n' "on disk now" "$label"
        fi
        printf '\n'
    }

    summary
    # The cd matters and is not pedantry: macOS refuses to unmount a volume any
    # process is sitting in, and the likeliest such process is the shell that just
    # ran this. It reports that as "Unmount was dissented by PID … (/bin/zsh)",
    # which names the mechanism but not the cause.
    warn "Eject before unplugging — from outside the volume, or your own shell dissents:"
    warn "  cd ~ && diskutil eject '$(volume_root "$TARGET")'"
}

# --- Entry point -----------------------------------------------------------

# Refuse anything but macOS, saying what it is instead and why that matters.
#
# The script leans on macOS throughout rather than in one place — BSD `stat -f`,
# the media share mounted under /Volumes by macOS's SMB client (whose decomposed
# listing the adb half is built around), openrsync's flag set, and the FAT
# behaviour preserves_name_form probes for. Elsewhere it would not fail cleanly
# but with a `stat` usage error halfway through a plan. Windows is named because
# it is where a reader is likeliest to try: Git Bash, MSYS2 and Cygwin say so
# through `uname`, and WSL — which `uname` reports as plain Linux — announces
# itself in WSL_DISTRO_NAME.
require_macos() {
    local system
    system="$(uname -s)"
    case "$system" in
        Darwin)
            return 0
            ;;
        MINGW*|MSYS*|CYGWIN*)
            system="Windows ($system)"
            ;;
        Linux)
            if [[ -n ${WSL_DISTRO_NAME:-} ]]; then
                system="Windows (WSL, $WSL_DISTRO_NAME)"
            fi
            ;;
    esac
    fail "$(printf '%s\n' \
        "this runs on macOS only, and this is $system." \
        "     It relies on BSD stat, the media share mounted under /Volumes by macOS's" \
        "     SMB client, and macOS's rsync — see docs/self-hosting/commands.md.")"
}

# The whole run: platform, arguments, then one transport or the other.
#
# CALLED BY `mt sync`, NEVER ON LOAD, so sourcing the file only defines things:
# `mt` sources it and then hands main the words after `sync`, and the test suite
# (tests/shell/) sources it for its definitions and drives a run with arguments
# of its own. The shell options are set here for the same reason: set at load
# time, they would be imposed on the test runner that sourced the file.
main() {
    set -Eeuo pipefail
    require_macos
    parse_args "$@"
    if [[ $TRANSPORT == adb ]]; then
        run_adb
        exit 0
    fi
    run_disk
}

# Executed rather than sourced, this is somebody reaching for the file as a
# command. Say what the command is, rather than either running without `mt`'s
# HOST or doing nothing silently.
if [[ ${BASH_SOURCE[0]} == "$0" ]]; then
    fail "this file is part of mt and is not run on its own — use: mt sync <area> <destination>"
fi
