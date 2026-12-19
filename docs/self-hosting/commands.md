# Commands

The commands you actually run once the box exists — two on the server, one on the workstation. Building
the box is [`03-production-deploy.md`](03-production-deploy.md); this page is the day after.

| Command | Runs on | For |
| --- | --- | --- |
| [`mixtape-prod-deploy`](files/mixtape-prod-deploy.sh) | the server | deploying `main` to production, or rolling back to a SHA |
| [`mixtape-dev-deploy`](files/mixtape-deploy-dev.sh) | the server | rebuilding the dev site from whatever is on disk |
| [`mt`](files/mt.sh) | the workstation | one-off artisan, logs, tinker, a shell and deploys, on either site |
| [`mt sync`](files/mt-sync.sh) | the workstation | copying a library area onto a local disk, or onto an Android phone |

> **`mt` is written for macOS.** Not incidentally — it depends on it. It guards against **bash 3.2**,
> which is what `/bin/bash` still is on a Mac and where expanding an empty array under `set -u` is an
> error rather than an empty expansion. `mt sync` additionally builds its whole rsync invocation around
> **openrsync**, the macOS `rsync` that is not rsync 3.x; reads volumes under **`/Volumes`**; compares
> filesystems and reads file sizes with BSD **`stat -f`**; and sweeps the AppleDouble sidecars that only
> a Mac writing to FAT creates. On Linux, the commands that drive the sites would need little more than
> a shebang change, while `mt sync` would need most of its flag choices revisited — the things it works
> around are not there.
>
> It installs on the machine you sit at, never on the server, and everything that talks to the server
> refuses to run until `HOST` at the top names it.

## On the server

### Routine deploys — `mixtape-prod-deploy`

```bash
sudo -u mixtape-deploy /usr/local/bin/mixtape-prod-deploy
```

That is the whole loop: push to `main`, run that on the server — or `mt deploy --prod` from the
workstation, which also refuses while you have commits `origin/main` lacks. Pass a commit SHA as an
argument to roll back to a known-good commit.

The script puts the site into maintenance mode first and **deliberately leaves it there if the deploy
fails** — serving new code against a half-applied migration is worse than showing a maintenance page.
It also refuses to run if the working tree is dirty, staged changes included, on the grounds that
someone hand-patched the box and `git reset --hard` would silently destroy their work, and refuses a
second run while one is going (the lock is in `mixtape-deploy`'s home, not in `/tmp`, where any
account could create the file first).

**The health check fetches the real page, past the maintenance page.** While the site is down,
`public/index.php` answers with the pre-rendered 503 before it loads a single class, so a 503 says
nothing about the new code. Every artisan step runs under the CLI's `php.ini`, which is not the pool's:
an `open_basedir`, a `disable_functions` entry or an extension only the CLI loads passes all of them
and breaks every request. So the script puts the site down with a secret made for that deploy, asks
`HEALTH_URL`'s host for `/<secret>` — the framework answers `302` with a bypass cookie — and then
requires `200` for `HEALTH_URL` itself, carrying that cookie. Anything else leaves the site in
maintenance. `HEALTH_URL` must therefore be a page a guest can open, on the canonical host. If lifting
maintenance at the end fails, the script says so and exits non-zero rather than reporting a deploy
that left production down.

### Rebuilding the dev site — `mixtape-dev-deploy`

The dev site works nothing like the above, and conflating the two is the main way to waste an
afternoon. It is **not a git checkout** — source arrives by SFTP from the workstation IDE — so there
is nothing to fetch. [`files/mixtape-deploy-dev.sh`](files/mixtape-deploy-dev.sh) rebuilds whatever is
already on disk:

```bash
mixtape-dev-deploy            # rebuild + migrate          (workstation: mt deploy)
mixtape-dev-deploy --fresh    # rebuild + migrate:fresh --seed   (mt deploy --fresh)
```

Install it as `/usr/local/bin/mixtape-dev-deploy` (755 root:root) and edit `HEALTH_URL` at the top.
Run it as your own admin user, never root, and never while an upload is still in flight — it cannot
detect a half-uploaded tree.

Four ways it deliberately differs from the prod script:

- **It does not cache config.** Prod ends with `config:cache`/`route:cache`; dev ends with
  `optimize:clear` and nothing else. Caching on dev would reintroduce the "editing `.env` changes
  nothing" trap on the box where you iterate most.
- **It installs dev dependencies.** No `--no-dev`; tests and debug tooling are the point of dev.
- **It runs at `umask 002`, not `027`.** Prod's mask exists so `www-data` can never rewrite prod code.
  Dev inverts that: the box is LAN-only and both you and the runtime write freely.
- **It normalizes `storage/` and `bootstrap/cache` ownership first.** This is the non-obvious one.
  php-fpm runs as `www-data` with its own umask, so files it creates at runtime
  (`storage/logs/laravel.log`, `bootstrap/cache/*.php`) come out `www-data:www-data 644` — not
  group-writable. The next rebuild runs as *you*, cannot overwrite them, and fails somewhere
  unhelpful: `composer install` dies inside `package:discover` because it cannot rewrite
  `bootstrap/cache/packages.php`. Re-normalizing each run makes it self-healing rather than a slow
  slide into a broken tree.

> **A note on both scripts' `HEALTH_URL`.** Write it quoted. Unquoted, the angle brackets in a
> `https://<placeholder>/` template are shell *redirections*, so an unedited copy fails with a
> confusing "No such file or directory" rather than saying what is wrong. The dev script quotes it
> and guards on the placeholder still being there.

#### A frontend change without a rebuild — `npm run dev` on the workstation

The dev site runs no Vite server of its own. A browser on your workstation loads the dev site's
frontend from `npm run dev` running there instead, so a change to Vue, TypeScript, SCSS or
`resources/app/lang` shows at once (HMR), without an upload and a rebuild of `public/build`. PHP,
Blade, `lang/*.php`, the icon sprite and everything else under `public/` still come from the dev
site, and still need an upload.

1. Set `DEV_SERVER_URL=http://localhost:5173` in the dev site's `.env`
   (`App\Http\Middleware\UseLocalDevServer`). Nothing else sets it, and production ignores it.
2. Run `npm run dev` on the workstation. It listens on `localhost:5173` alone, refuses to move to
   another port while that one is taken, and answers CORS for an HTTPS site whose name ends in
   `.local` (`vite.config.ts`) — if your dev site is called something else, that pattern is the line
   to change.
3. Open `https://<your-dev-host>/?dev-server=on` once. That browser keeps loading from the
   workstation, across restarts, until `?dev-server=off`, or 30 days after the last
   `?dev-server=on`; every other browser and device keeps the built bundle. A page served over HTTPS
   may load `http://localhost`, since a loopback address is not mixed content. Chrome may ask once
   whether the site may access apps and services on this device: allow it.

The browser resolves `localhost` to its own machine, so the dev server is never reachable from the
LAN, and the server needs no port, proxy or firewall rule for it. While a browser loads from it, the
app sends no Content-Security-Policy (as with `public/hot`), so a violation shows only with the built
bundle and in the Playwright suite. A blank page with the cookie set means the dev server is not
running: start `npm run dev`, or open `?dev-server=off`.

### Running artisan in production

```bash
sudo -u www-data /usr/bin/php /var/www/mixtape.prod/artisan <command>
```

Always as `www-data`, so anything artisan writes is owned by the runtime user.

> `artisan tinker` fails with `Writing to directory /var/www/.config/psysh is not allowed` — www-data's
> home is deploy-owned by design. Give it a home of its own for the one command, made by www-data, so
> nobody else can enter it:
>
> ```bash
> H=$(sudo -u www-data mktemp -d)
> sudo -u www-data env HOME="$H" XDG_RUNTIME_DIR="$H" /usr/bin/php /var/www/mixtape.prod/artisan tinker --execute='...'
> sudo -u www-data rm -rf "$H"
> ```
>
> **Not `HOME=/tmp`.** psysh then reads `/tmp/.config/psysh/config.php` and keeps its history beside
> it — a fixed path in a directory every local account can write to, so whoever creates it first runs
> code as `www-data` the next time anyone opens tinker. `XDG_RUNTIME_DIR` too, because without it
> psysh falls back to a fixed `/tmp/psysh`. `mt tinker --prod` does all of this for you.

`artisan about` is the fastest way to see what the application actually believes about its
configuration — particularly the mail and database drivers, which is where a stale config cache shows
up.

### Measuring ReplayGain

`app:replaygain` writes loudness tags into the media files
([`player.md` → *ReplayGain*](../player.md#replaygain--levelling-loudness-between-tracks)). Week to
week its timer meets only the folders added since; **the first run is made by hand**, because over an
unmeasured collection it decodes every file and rewrites every one of them — the one command in this
app that writes into the thing whose loss is permanent.

**One run serves every site, and each site's database learns it from its own scan.** The tags are in
the shared `/var/media`, so the weekly unit runs once, from prod — two sites running rsgain would
race over the same files. But a site reads them only through its own `app:update`, and only a scan
running code that knows the tags: an older scan still sees the changed mtime, re-reads the file
without them, and records the new mtime, so the fast path skips that file from then on. **Deploy
(and migrate) every site before the first run.** A site that missed it reads the tags in with
`app:update --reread` once it has the code.

**The first scan after the run is a `--reread` all the same.** `-S` skips a folder whose files all
carry tags already — written by another tool before this app read them — so those files are never
rewritten, their mtimes never move, and a plain scan's fast path never opens them unless step 6
measures them again.

1. **Install rsgain** (a Debian package from Debian 13; it brings the ffmpeg libraries) and the
   `ffmpeg` tools for the checks below:

   ```bash
   sudo apt install rsgain ffmpeg
   ```

2. **Prove the backup restores** — the album, dump and `.env` rehearsal and the `check --read-data` in
   [`04` → *Restore, and rehearse it*](04-going-public.md#restore-and-rehearse-it), against a snapshot
   taken after the last change to the collection. "The archive exists" is not "the archive restores";
   do not go on without both.

3. **Trial on a scratch copy.** Copy a few awkward albums — a multi-disc set, a folder with `[` in its
   name, a file with an umlaut — and measure the copy:

   ```bash
   T=/var/tmp/replaygain-trial
   sudo -u www-data mkdir -p "$T"
   sudo -u www-data cp -a "/var/media/music/<Artist>/<Album>" "$T/"
   sudo -u www-data /usr/bin/php /var/www/mixtape.prod/artisan app:replaygain --path="$T" -v
   ```

   Then check each copied file against its original:

   ```bash
   ffmpeg -v error -i "$F" -f null -                         # decodes to the end: prints nothing
   ffmpeg -v error -i "$F" -map 0:a -c copy -f md5 -         # the AUDIO's hash: same as the original's
   ffprobe -v error -show_entries format_tags "$F" | grep -i replaygain   # four tags
   ```

   The audio hash is the one that matters: a tag is not audio, so the copy and the original must give
   the same one — the same property the scanner's identity rests on. Remove the scratch copy after.

4. **Stop the backup and the scan for the duration.** The run is long — 13,000 files and 100 GB took
   17 minutes on eight cores at six threads — and neither may meet it:
   restic reading a file mid-rewrite stores whatever half it saw, and a scan records the new mtime of a
   file whose tags are not written yet — after which its fast path skips that file for good.

   ```bash
   sudo systemctl stop mixtape-restic.timer mixtape-library-scan.timer
   ```

5. **Measure the library** as a transient unit, so a dropped SSH session cannot kill it half-way — a
   tag that outgrows a file's padding is written by rewriting the file, and an interrupted rewrite is a
   truncated mp3:

   ```bash
   sudo -u www-data touch /var/tmp/replaygain-started          # step 6 finds what the run skipped by it
   sudo systemd-run --unit=mixtape-replaygain-first --uid=www-data --gid=www-data \
     -p Nice=10 -p IOSchedulingClass=idle --working-directory=/var/www/mixtape.prod \
     /usr/bin/php artisan app:replaygain --threads=4
   sudo journalctl -fu mixtape-replaygain-first              # Ctrl-C stops following, not the run
   ```

6. **Measure again what `-S` skipped, once the run has finished:** `systemctl is-active
   mixtape-replaygain-first` no longer says `active`, and the journal's last line reads `ReplayGain
   written.` (a failed run ends on rsgain's error instead, and its unit stays listed as `failed`).
   The app reads an older tool's tags in either spelling, but their values are not always sound, and
   one it cannot parse reads as unmeasured. The skipped folders are the ones whose files the run left
   alone; measuring them without `-S` puts every file on one measurement. rsgain takes one folder per
   call, and this is a transient unit for the same reason as step 5:

   ```bash
   sudo systemd-run --unit=mixtape-replaygain-skipped --uid=www-data --gid=www-data \
     -p Nice=10 -p IOSchedulingClass=idle /bin/bash -c \
     "find /var/media/music /var/media/audiobooks -iname '*.mp3' ! -newer /var/tmp/replaygain-started \
       -printf '%h\0' | sort -zu | xargs -0 -r -P6 -n1 rsgain easy -m 1 -q"
   sudo journalctl -fu mixtape-replaygain-skipped
   ```

   As in step 3, a file's audio hash must not move, so take the hashes of those folders' files first
   and compare them afterwards.

7. **Scan, once that has finished** (`systemctl is-active mixtape-replaygain-skipped` no longer says
   `active`) — and only then. Read the tags in and start the timers again.
   The backup takes the rewritten files at its next run — at once if its slot came round while the
   timer was stopped, because the timer is `Persistent`, otherwise at its usual hour:

   ```bash
   sudo -u www-data /usr/bin/php /var/www/mixtape.prod/artisan app:update --reread
   sudo systemctl start mixtape-restic.timer mixtape-library-scan.timer
   ```

   Nothing plays differently until the scan has read the tags in, and every track keeps its id.
   `--reread` re-reads every file, so it also covers a scan that ran too early.

8. **Expect the one-off cost.** Every mtime moved, so the next `mt sync` copies every file again, and
   the next backup reads every file again (restic's chunking keeps what it uploads to the parts that
   changed).

9. **Enable the weekly timer** —
   [`03` → *Scheduled ReplayGain*](03-production-deploy.md#scheduled-replaygain).

## On the workstation (macOS)

### Driving both sites — `mt`

Everything above assumes you are already logged into the server. In practice most artisan calls are
one-offs — put dev into maintenance, check `about` on prod, tail a log — and doing them by hand means
remembering which site runs as which user, then typing a different `ssh` line for each.

[`files/mt.sh`](files/mt.sh) is a thin wrapper for exactly that. Install it on the **workstation**,
not the server, with [`files/mt-sync.sh`](files/mt-sync.sh) — the code behind `mt sync`, below —
beside it in the same directory, which is where `mt` looks for it:

```bash
install -m 755 mt.sh      ~/.local/bin/mt           # ensure ~/.local/bin is on $PATH
install -m 644 mt-sync.sh ~/.local/bin/mt-sync.sh   # sourced by mt, never run on its own
```

Then edit `HOST` at the top of `mt` to your ssh alias. It refuses to run until you do. `REPO`, your
local clone, is needed only by `mt deploy --prod`, which refuses until it is set.

```bash
mt artisan down --dev         # dev into maintenance
mt artisan up --dev
mt artisan migrate --prod     # prompts for your sudo password
mt artisan about --prod
mt logs -f --dev
mt logs --auth --prod       # the auth.log that feeds fail2ban
mt tinker --prod
mt shell --dev
mt deploy                     # rebuild the dev site (--fresh: migrate:fresh --seed)
mt deploy --prod              # deploy origin/main
mt deploy <sha> --prod        # roll back to a known-good commit
```

The `--dev` / `--prod` flag may appear **anywhere** in the line and is stripped before the rest is
forwarded, so `mt artisan down --dev` and `mt --dev artisan down` are the same command and artisan
never sees the flag. `mt sync` is the exception: it takes no target, and refuses one.

#### How mt decides things

**Dev is the default target.** Prod is only ever touched when you explicitly type `--prod`, so a
forgotten flag can only ever hit the throwaway site. This is the single most useful property of the
wrapper and the reason not to make the target a positional argument.

**The two targets run as different users**, mirroring the [ownership model](03-production-deploy.md#the-deploy-model-in-one-paragraph) the build establishes rather
than inventing a third convention:

| | Runs as | Why |
| --- | --- | --- |
| dev | you, directly | you own the tree (`<admin-user>:www-data`, 2775); artisan writing as you is correct |
| prod | `sudo -u www-data` | your account is not in `www-data` and cannot even traverse `2750` prod; this is the same invocation the deploy script uses, so everything artisan writes stays owned by the runtime user |

Running prod artisan as any other identity leaves files `www-data` cannot rewrite, and that surfaces
much later somewhere confusing — the same failure described under *Rebuilding the dev site*.

**The prod sudo hop prompts for your own password.** `mixtape-deploy`'s `NOPASSWD` rule belongs to
that account, not yours, so there is no way to make this passwordless without widening sudoers. Treat
the prompt as a feature: one more beat of friction between a typo and production.

**Destructive migrations against prod require typing `PRODUCTION` first.** `migrate:fresh`,
`migrate:refresh`, `migrate:reset`, `migrate:rollback` and `db:wipe` are one fumbled flag away from
their harmless dev equivalents. Laravel asks as well — prod always gets `ssh -tt`, so artisan has a
terminal and its own "Are you sure?" fires — but that is a yes/no on the far side of the connection,
after the command was sent, and a habitual `--force` skips it. The wrapper therefore asks on the
*workstation* side, before anything is sent, reading from `/dev/tty` so a piped stdin cannot answer for
you; with no terminal at all, the answer is no.

It recognises the commands the way artisan does, not by exact spelling: Symfony's console runs any
unambiguous abbreviation, segment by segment, and ignores case when nothing matches exactly — so
`migrate:fr`, `mig:fresh`, `db:w` and `DB:WIPE` are asked about too. Leading options do not hide the
command (`--no-interaction migrate:fresh`), nor does an option's value written with a space
(`--env production db:wipe`). A plain `migrate` is never asked about: one segment never resolves to a
two-segment command, and it is the forward migration every deploy runs.

**`mt deploy` only starts the server's deploy script.** Maintenance-mode handling, the dirty-tree
refusal and the health check stay in `mixtape-prod-deploy` / `mixtape-dev-deploy`; the wrapper
bypasses none of them. It adds the one guard that can only run on the workstation: prod deploys
`origin/main`, so `mt deploy --prod` refuses while `HEAD` has commits `origin/main` lacks — that
deploy would report success with older code. The check fails closed: no repository at `REPO`, or an
`origin` it cannot reach, refuses too, rather than reading as "nothing unpushed". With a SHA (a
rollback) there is nothing to compare, and the check is skipped.

#### mt traps

- **`cd <site> && sudo -u www-data …` fails on prod with "Permission denied".** The `cd` runs as
  *your* login user, and only the `sudo` after it switches to `www-data` — so on the `2750`
  deploy-owned tree the command dies before sudo is ever reached. The fix is not to `cd` at all:
  artisan resolves its base path from its own location (`__DIR__`), not the working directory, so an
  absolute path behaves identically from any cwd. Confirm for yourself with
  `cd / && php /var/www/mixtape.dev/artisan about`. Where a `cd` genuinely is wanted — an interactive
  shell — it has to happen *inside* the sudo.
- **`sudo -u www-data -s` exits immediately.** `-s` runs the target user's login shell, and
  `www-data`'s is `/usr/sbin/nologin` by design, so you get "This account is currently not available"
  rather than a shell. Name the shell explicitly (`sudo -u www-data bash`), and give it a private
  `HOME` (as for tinker, above) so it is not trying to write history into `/var/www` — never
  `HOME=/tmp`, where an interactive bash would run whatever `/tmp/.bashrc` somebody left there.
  `mt shell --prod` does.
- **`storage/logs/laravel.log` does not exist on prod.** The two sites run different log drivers: dev
  is `single`, which writes exactly that file, while prod's `.env` sets `LOG_CHANNEL=stack` and
  `LOG_STACK=daily`, and Laravel's **daily** driver writes `laravel-YYYY-MM-DD.log` instead. Anything
  that hardcodes `laravel.log` works on dev and fails on prod with a bare "No such file or directory".
  Resolve the newest `laravel*.log` at read time instead — that is right under either driver, and
  survives the date rolling over. Note the auth channel is a *separate* `single` file,
  `storage/logs/auth.log`, which is what the fail2ban jail reads.
- **`artisan tinker` on prod needs a `HOME` of its own** — the psysh problem noted above. The wrapper
  gives every prod session a fresh one: a `mktemp -d` run *as* `www-data` inside the remote command,
  so the directory is `0700` and only `www-data` can enter it, with `HOME` and the XDG directories
  pointing into it and an `EXIT` trap removing it when the session ends. It applies to both
  `mt tinker --prod` and `mt artisan tinker --prod`, since they are the same underlying command, and
  to `mt shell --prod`.
- **macOS ships bash 3.2**, where expanding an *empty* array under `set -u` is an "unbound variable"
  abort, not an empty expansion. `"${ARGS[@]}"` therefore breaks the commonest call of all —
  `mt tinker --dev`, which has no remaining arguments. Every such expansion needs the
  `${ARGS[@]+"${ARGS[@]}"}` guard.
- **A TTY mangles pipes.** `ssh -t` translates LF to CRLF, so `mt artisan route:list --dev | grep …`
  would silently see `\r` on every line. The wrapper allocates a TTY only when stdout is a terminal —
  except on prod, which must force one (`-tt`) so sudo can prompt. Piping prod output does therefore
  yield CRLF; that is the one accepted rough edge.

#### Tab completion (zsh)

[`files/_mt`](files/_mt) completes the subcommands, the artisan commands, the target flags, and
`mt sync`'s areas, destinations and flags — the mounted volumes under `/Volumes` first, then `adb:`.
Install it into any directory on `$fpath` — under oh-my-zsh, `$ZSH_CUSTOM/completions` is already
there:

```bash
cp _mt ~/.oh-my-zsh/custom/completions/_mt
rm -f ~/.zcompdump* && exec zsh          # see below — this line is not optional
```

The artisan list is **static on purpose**. Completing from the live `artisan list` would open an ssh
connection on every `<TAB>` — and on `--prod` block on a sudo password prompt with no terminal to
render it. The list drifts as the app grows; that is fine, because completion is a convenience and
never a whitelist. Anything absent still runs when typed in full.

Three things that made this harder than it looks, all of which fail *silently*:

- **oh-my-zsh caches completions** in `~/.zcompdump-<host>-<version>` and rebuilds it only when the
  OMZ revision or the **`fpath` string** changes. `$ZSH_CUSTOM/completions` is on `fpath` whether or
  not it contains anything, so *adding a file there does not invalidate the cache*. Restarting the
  shell is not enough; delete the dump.
- **`_describe` splits each entry on the first unescaped colon.** Artisan commands are full of colons,
  so every one must be written `\:`. Miss it and the entry half-works in a way that looks plausible in
  the list: `'config:show:…'` completes the value `config` with the description
  `show:show a resolved config value`, and inserts the wrong command.
- **Candidates starting with `-` are options**, and options are only displayed when the surrounding
  context has requested the `options` tag. Inside a nested `_arguments` state that negotiation does not
  happen, so `_describe` reports success while displaying nothing — `mt artisan down --<TAB>`, the
  commonest position of all, completes silently to nothing. Use `_wanted options expl … compadd`,
  which requests the tag explicitly.

### Copying the collection onto a disk or a phone — `mt sync`

The other thing a workstation wants from the server is the media itself — filling a USB stick for a
car, or a phone. `mt sync` does that one job, and shares almost nothing with the rest of `mt`. Every
other `mt` command ends in `exec ssh HOST <remote-command>`, and everything below its parser — the
`printf %q` quoting for the remote shell, the TTY policy, the `sudo` hop, resolving a target to a site
directory — exists to run something *on the server*. A sync's destination is a path on the
workstation and needs none of it, so `mt` branches to [`files/mt-sync.sh`](files/mt-sync.sh) on the
first word, **before** any of that runs; the two share the entry point, `HOST` and `mt help`, and
nothing else.

**It refuses `--dev` and `--prod`.** The media library belongs to neither site, because both read the
same collection, and `mt` strips a target flag from anywhere on the line for every other command — so
`mt sync … --prod` would otherwise parse cleanly and mean nothing. A flag that parses and then does
nothing is worse than one that is rejected; typed in front of `sync`, where the branch never sees it,
it is refused too.

There is nothing to install beyond `mt` itself and the `mt-sync.sh` beside it (above), and the
completion comes with `_mt`. **`HOST` is `mt`'s:** a disk sync refuses until it is edited, while a
phone sync never reads it (see *The adb transport*). Keeping the sync in a file of its own rather
than inside `mt.sh` is what lets the test suite source it and call its functions one at a time,
which a script that parses its arguments at top level cannot offer.

**macOS only, and it says so.** The sync leans on macOS throughout rather than in one place — BSD `stat -f`,
the media share mounted under `/Volumes` by macOS's SMB client, openrsync's flag set, the way macOS
writes names to FAT — so anywhere else it would not fail cleanly but with a `stat` usage error halfway
through a plan. It checks first and names what it found instead: Windows by name, whether through Git
Bash, MSYS2, Cygwin or WSL (which reports itself to `uname` as plain Linux). Its tests live in
`tests/shell/` and run with `npm run test:shell`; see [`docs/testing.md`](../testing.md).

```bash
mt sync music /Volumes/<usb-label>/              # add what is missing, update what changed
mt sync music /Volumes/<usb-label>/ --mirror     # …and delete what the library no longer has
mt sync music /Volumes/<usb-label>/ -n           # print the plan, write nothing
mt sync audiobooks /Volumes/<usb-label>/Books/

mt sync music adb:                               # …or onto an Android phone over USB
mt sync audiobooks adb: -n
mt sync music adb:/storage/emulated/0/Music      # the same thing, spelled out
```

**One command, two transports, and the destination's shape picks which.** A destination that is a path
is filled by rsync over ssh, straight from the server; one written `adb:` is an Android device over
USB. What the two halves share is every decision that is about the *library* rather than about the
wire — which areas exist, which files are worth carrying and the case-insensitive spelling of that
list, what counts as junk, how many times to retry, what a summary should say. As two scripts those
lists exist twice and drift apart silently: the `.JPG` fix below is exactly the kind that lands in one
copy and not the other. A prefix rather than a flag, because a flag can be left off while a missing
prefix leaves no destination at all — and *not* a guess from the path, since `/storage/emulated/0/Music`
is a perfectly legal local path and a script that decides what a destination means by pattern-matching
it is one mount point away from writing 86 GB to the wrong device.

Once per disk, stop macOS indexing something a head unit has to read:

```bash
sudo mdutil -i off /Volumes/<usb-label>
sudo rm -rf /Volumes/<usb-label>/.Spotlight-V100
touch /Volumes/<usb-label>/.fseventsd/no_log
```

**Mirror music to the volume root, not into a subfolder.** At the root, every path on the disk is
exactly the area-relative path the database stores, so a playlist exported from the app with an
**empty** path prefix resolves on the disk verbatim — which is what `config/mixtape.php` means when it
says a prefix describes "the machine doing the listening". Put the `.m3u` files at the root, beside
the artist folders.

#### How mt sync decides things

**It carries audio and cover images, not the tree.** A library accumulates spreadsheets, helper
scripts and OS droppings that have no business on a car stick, so the filter is an allowlist —
`--include='*/'` to descend, the media globs, then `--exclude='*'` — with `--prune-empty-dirs` so a
folder that held nothing else is not created at all. `--all` turns it off. The audio extensions
mirror the app's `scan.extensions`; if the scanner learns a format, this is the other place to teach
it.

The globs are written as character classes — `*.[Jj][Pp][Gg]`, not `*.jpg` — because **rsync's
patterns are case-sensitive and the scanner's are not.** A library the app is perfectly happy with
can hold a `.JPG` among a thousand `.jpg`, and a plain lowercase glob leaves those albums on the disk
with no cover art while reporting nothing wrong. Measured here: exactly two files, which is precisely
the size of mistake that never gets noticed.

**`-rt`, never `-a`.** FAT32 and exFAT store no ownership, permissions or symlinks, so `-a` asks for
four things the filesystem cannot hold. Nothing needs subtracting afterwards, which is fortunate —
see the flag table below.

**`--modify-window=1` is the flag whose absence is silent and expensive.** FAT records modification
times to a two-second granularity. Without the window every file looks changed on every run, so a
"top up" re-sends the whole library, and nothing anywhere reports a problem.

**`--whole-file`, because the disk is the slow end, not the wire.** rsync's delta algorithm saves network
bytes by reading the old copy back off the destination and rebuilding the file from it beside the old
one. That is the right trade over a slow link and the wrong one into a USB stick on a LAN, where reading
and rebuilding cost far more than sending the file again. Measured, re-sending a library whose tags had
changed inside their padding — every file the same size, every file different — onto the same FAT stick
over gigabit: **2 MB/s** by delta, **34 MB/s** whole.

**A change of clocks is what the window cannot absorb, so the disk is re-stamped instead.** FAT stores
a modification time as a wall-clock reading with no zone, and macOS converts it with the UTC offset in
force *now*, not the one in force when the file was written. Once the clocks change, every file
written in the other season reads exactly an hour off with its size unchanged, and rsync re-sends the
area to change nothing but timestamps. Measured on this collection: every file on the stick 3,600 s
late, and a plan of 11,104 files to copy for an 87 GB area that had not changed. It flips back in
spring, so a disk filled in one season is re-sent in the other. `--modify-window=3601` would hide the
shift, and with it any same-size re-tag made within an hour or two of the copy already on the disk —
and a tag edit very often keeps the size, because ID3v2 pads. So before the plan, `mt sync` lists the
server's files (one ssh call, through the same filter rsync is given) and writes the server's time onto
every file whose size matches and whose time is off by *exactly* the zone's shift, to within the
window. A real edit is off by whatever it is off by. Correcting 11,061 files took about a minute, where
the copy would have taken hours. The shift is read off the time zone rather than assumed to be an hour,
so a zone without daylight saving skips the listing altogether; a dry run only counts the files, and
says that the plan it prints still includes them.

**Resumability is retries, not a resume protocol.** rsync is already incremental, so the honest
answer to a dropped connection is to run it again — `--partial-dir` keeps the file that was in flight,
and the loop re-runs up to `--attempts` times with a backoff. What makes that work is `--timeout`: an
interrupted transfer has to *fail* before it can be retried, and without an I/O timeout a stalled
connection simply hangs. Exit codes that mean the invocation is wrong (`1`, `2`, `4`) are not retried,
because they will fail identically five times; nor is `25`, the deletion cap below.

**`--mirror` is refused where the filesystem renames what you write.** macOS writes a filename to FAT
in *decomposed* form — `é` becomes `e` plus a combining accent — while the server stores whatever the
tagger wrote, here precomposed. Lookups are normalisation-insensitive, so transfers are unaffected and
stay idempotent; a directory *listing* is not, so rsync reads back a name that is not in its send list
and calls a correctly-copied file extraneous. Measured on this collection: **0 files to copy and 553
to delete**, every one an accented title sitting there and playing fine. A mirror would delete them
and re-copy them on every run, for ever. So the property is *probed* rather than assumed — write one
precomposed name into the destination, read the directory back, see which form returns — because it
belongs to the volume and not to any list of filesystems a script could keep: the same Mac preserves
on APFS and decomposes on FAT. It refuses rather than asking, because 553 deletions of good files is
not something a yes/no prompt should be able to wave through, and dropping `--mirror` loses nothing
but the deletions.

**Two more destination guards, because the mistake is expensive.** The directory is never created — a
mistyped volume name does not exist, so the run fails instead of quietly filling the boot disk — and
its device number must differ from `/`'s. Device numbers rather than parsing `df`'s mount-point
column, which cannot be split safely when a volume name contains a space. `--mirror` adds a third:
it requires a destination on a local `/dev/…` disk, because the library's own Samba share is very
likely mounted on the same workstation, and `mt sync audiobooks /Volumes/<share>/music/ --mirror` would
otherwise faithfully delete the music collection off the server.

**Deleting from the disk is confirmed, but not with a typed word.** `mt` demands one for a production
migration because that data exists nowhere else. Here everything on the destination is a copy of
something the server still has, so a wrong answer costs a re-run — the question exists only so a
`--mirror` that would empty the disk cannot pass unnoticed, and it is asked only when the plan
actually contains deletions.

**With no terminal to ask on, the answer is no — unless `--yes` gave it in advance.** A run from
launchd, over `ssh` without a TTY or with stdin from `/dev/null` has nobody to answer, and deleting
unasked there is exactly the unnoticed `--mirror` the question exists for. So such a run refuses,
having copied and deleted nothing, and says to add `--yes`:

```bash
mt sync music /Volumes/<usb-label>/ --mirror --yes   # unattended: agree to the plan's deletions
```

**The real run never deletes more than the plan showed**, asked or not. The plan's count goes to
rsync as `--max-delete`, so a library that lost files between the plan and the copy cannot turn an
approved "delete 3" into "delete 3,000": rsync stops at the count and exits `25`, which is never
retried, and the next run shows the new plan. The cap counts down across retries, so deletions an
interrupted attempt already made come off it. With nothing left to delete, `--delete` is not passed
at all, because openrsync reads `--max-delete=0` as *no limit*.

**The AppleDouble sweep is not optional.** macOS stamps a file it creates with an extended attribute,
and FAT cannot store one — so the volume driver spills each into a 4 KB `._<name>` sidecar beside the
real file. The library's own files carry no extended attributes at all; these are made on the way in,
which is why an `--exclude` cannot prevent them, and an eleven-thousand-file library otherwise
arrives with **12,319** phantom files that a head unit lists as tracks. `dot_clean` does not finish
the job on FAT: measured on two files, it merged one sidecar, left the other and the directory's own
behind, and restored the extended attribute it had just merged, which spills again.

**Deleting the sidecar is the whole cure, and an `xattr` pass is the trap.** On FAT the sidecar *is*
where the attribute is stored, so `xattr -l` on a swept file already comes back empty — an
`xattr -rc` pass over the tree removes nothing the delete has not, and over twelve thousand entries
it runs for **minutes**, a syscall at a time, while the transfer looks like it has hung. That is worth
stating plainly because the intuitive order — remove the artefact, then clear the cause — is both
redundant and the slowest possible way to do nothing.

They come back on **every** run, not only the first: rsync re-stamps directory times whenever it walks
the tree, so a pass that transfers nothing still leaves a sidecar beside each of ~1,300 directories.
The sweep therefore hangs off the shell's `EXIT` trap rather than sitting after the transfer loop —
`fail` exits, so a run that gives up after its retries would otherwise skip it and leave every sidecar
it made on a disk somebody is about to unplug. The same trap covers Ctrl-C and a closed terminal, and
it is armed only once the destination is validated. A dry run is exempt: `-n` must leave the disk
exactly as it found it. The partial directory is never swept, because on an interrupt it holds the
file that was in flight — the whole reason for keeping it.

**A folder the sweep cannot read must not stop it.** A stick that macOS has indexed or trashed on holds
`.Spotlight-V100` and `.Trashes`, which refuse to be read (`Operation not permitted`), so `find` — and
`du`, for the summary — walk everything else and then exit 1. Under `pipefail` and `set -e`, a count
read from such a pipeline ends the run on the spot: silently, because the message went to `/dev/null`,
before a single sidecar is deleted, and before the summary is printed. Measured: 12,539 sidecars on a
stick whose every run had reported nothing wrong. Both pipelines are written `{ … || true; } | …`; a
sidecar inside a folder nobody may read cannot be deleted from here anyway. The re-stamp above makes
the sweep matter as much after a change of clocks as after a copy, because writing a file's time is
enough to earn it a sidecar.

**Progress is counted, not measured.** The dry run that produces the plan also produces the file
count, so the real run is filtered through `awk` into one updating `[n/total pct%]` line — openrsync
has no `--info=progress2` to do it properly. The count is carried across attempts in a temporary
file, or the display would jump backwards after a dropped connection.

**The run ends with a summary, not just a last progress line**, because "how far along is it" and
"what did that just do to my disk" are different questions. New files and updated ones are counted
separately, straight off the itemized flags — a transfer whose every attribute slot is `+` was not
there at all, any other flag string means it was and something differed — alongside deletions,
sidecars swept, bytes moved with the rate they moved at, and elapsed time. Every row is a measurement
the run actually took rather than a restatement of the plan; the two differing is exactly the case
worth seeing.

That `awk` runs under **`LC_ALL=C`**, which is not a detail. rsync's itemized output is not
guaranteed to be valid UTF-8: it escapes some non-ASCII bytes in a filename as `\#NNN` octal and
passes others through raw, so `Tír na mBan.mp3` arrives as a lone `0xC3` followed by the literal text
`\#255`. In a UTF-8 locale `awk` then prints `towc: multibyte conversion failure` once per such line.
It keeps going and the transfer is unaffected — but on a collection with any accented titles the
warnings bury the display they are printed over. Byte-oriented `awk` never attempts the conversion.

#### The adb transport — filling a phone

`adb push`, not a mounted device. Copying through a mounted Android device — MacDroid, gvfs-mtp, any
File Provider — measured **~2.5 MB/s** sustained against **~33 MB/s** for `adb push` over the same
cable, which is 85 GB in ~45 minutes rather than ~10 hours. A short test copy to such a mount is
deceptively fast, because the File Provider absorbs it into a local cache and returns before the
device has the data; only a rate measured over minutes is real. Those mounts also leave Finder's
`" 2"` duplicates behind when a write is interrupted halfway. rsync is no help here either: it cannot
address an adb device at all, and through a File Provider mount it is worse than useless for a sync,
because the mount does not report modification times reliably and every run re-sends the whole
library unless `--size-only` is passed.

**There is no ssh in that half.** `adb push` reads a *local* path, so the source is the media share
this workstation already mounts (`LOCAL_MEDIA_ROOT`, `/Volumes/media` by default — the same answer
`config/mixtape.php` gives as the default `.m3u` path prefix, to the same question). Staging through a
local copy first, server → disk → device, would need 86 GB of somewhere to put it for a byte-identical
result. `HOST` is therefore never consulted, and `mt sync music adb:` works with `mt`'s `HOST` still
unedited.

**Every name is pushed precomposed, the way the server spells it.** macOS's SMB client lists every
name *decomposed* — `ä` as `a` plus a combining diaeresis — whatever the server stores, and `adb push`
names the device file after the path string it is handed. A library copied straight off that listing
therefore lands decomposed: it plays when browsed to, and an exported `.m3u` — whose lines carry the
database's bytes, the server's precomposed spelling — cannot reach it. Measured with Poweramp on this
collection: 845 tracks skipped as unplayable from a playlist, including every plain-named track under an
accented *folder*. So the source listing is normalised to NFC before anything compares it, in Perl
rather than `iconv -f UTF-8-MAC`, because iconv converts in fixed buffers and leaves a letter whose
accent falls across a boundary decomposed — one name in 14,268, silently.

**A file is opened by the name the share listed, and the device is told the precomposed one.** The
share cannot be trusted to open a precomposed path: Samba compares names byte for byte, so a spelling
the client did not list reaches the server however the client converts it, and macOS's client finds
the precomposed form of every Latin-1 accent and not of `ō` (U+014D) — `stat` by the precomposed path
says *No such file*, by the listed one it finds the file, while the server holds it precomposed. So the
manifest keeps both spellings. Because `adb push` names a device file after its source's basename, a
file whose name changes under precomposing is pushed on its own to an explicit device path; every
other file, a plain name in an accented folder included, still goes in a chunk to a folder created
precomposed.

**Reserved characters are pushed the way the server stores them, too.** Windows forbids
`" * : < > ? \ |` and the control characters in a name, so macOS's SMB client writes each through a share
as a private-use character — `?` as U+F025, the Services for Macintosh table — and the server stores that.
Listing the share, the client decodes them back to ASCII, and the phone refuses a file named with any of
them (`Operation not permitted`, measured for every member of the set); inside one `adb push` of a whole
folder, that one refusal fails the rest of the folder with it. The private-use spellings are accepted, and
they are what an exported `.m3u` carries, so the listing is re-encoded before anything compares it; a
trailing space or period, which the table also covers (U+F028, U+F029), goes back the same way. It is
never a guess: a name the server holds with a *literal* reserved character, trailing space or period
reaches the client as a mangled 8.3 name (`PGHHSE~5`), not as itself, so a reserved character in the
listing can only have come from the private-use range. The file is still opened by its listed name,
which the client maps back on the way out.

**A device that already holds decomposed names is refused, not repaired.** Android's shared storage is
*casefolded*: both spellings of a name are one entry, so the storage finds the file either way, and it
is only the *listed* spelling that is wrong. That cannot be fixed in place from a script. Pushing over
such a file rewrites a file's name but never a folder's, and a rename races the kernel's name cache:
once anything has looked up the precomposed spelling, that cached entry keeps answering — measured, still
120 s after its folder had moved away — which strands a folder halfway through a two-step rename or makes
it look like a clash with itself. A folder that is deleted and pushed again takes the new spelling
cleanly, cache or no cache. So the run lists the outermost decomposed library folders, copies nothing,
and says to delete them; the next run puts them back precomposed. Only names whose precomposed spelling
is a library path count, so the owner's own files — a file manager's `@Recycle` included — never block a
sync.

**It compares size and modification time, from one listing of each side — and `adb push --sync` is
the trap that looks like the whole answer.** `--sync` decides file by file inside the push, so there is
no plan to dry-run, count or weigh against the free space, and it names each device file after the
share's spelling; it compares timestamps alone, and in practice re-pushed files that were already on
the device and byte-identical. So both sides are reduced to a manifest of *directory, file, size,
modification time*, and the plan is every source file the device does not hold at the same size **and**
the same time. The time is what catches a tag rewritten inside its ID3 padding, which keeps the size:
ReplayGain's first run does that to most of a library — measured, 9,760 of the 9,998 music files it
changed — and a plan by size alone would leave the phone holding the old bytes for good. It works
because `adb push` gives the device copy the source's modification time, so a copy `mt sync` pushed
matches to the second until the server's file changes; a copy that arrived another way carries a time
of its own and is sent once. A difference in **either** direction counts, because a file restored from
a backup comes back with an older time. The plan says how many of its files replace a changed copy,
and the summary counts new and updated files apart.

**The verification is the next plan.** After a push pass both manifests are read again and the diff
recomputed, so the run can only finish once every file the library holds is on the device at the right
size and time — a stronger claim than "no push reported an error", which a truncated file or a dropped directory
level both satisfy. It is also why the two sides' *totals* are never compared: a phone's media folder
holds the owner's own music, a file manager's `@Recycle` and a player's thumbnail cache, so equal sums
would be the wrong question and an unequal one the wrong alarm. The device manifest is a lookup table,
not a mirror; a file the library does not have is simply never looked up.

**Free space is checked before a byte moves**, because the phone deliberately does not hold
everything. A run that fills the device and then fails on file nine thousand reports a push error,
which reads like a cable fault. What it weighs is what the run *adds*: a new file's whole size, but only
what an updated one grew by, since the push replaces the old copy. Weighed by the bytes sent, re-sending
most of a library after a ReplayGain run would be refused by any phone with less free space than the
library holds.

**`--mirror` is refused outright, and not for want of an `rm`.** On a car stick everything present is
a copy of something the server still has, which is the assumption `--delete` rests on. A phone's media
folder is shared user space, so the same flag would mean "delete anything I did not send" — and the
phone is carrying only as much of the library as fits, which makes "extraneous" a question the source
cannot answer. An rsync option (`--bwlimit=`, `--stats`) is refused rather than ignored for the same
reason `mt sync` refuses `--dev` and `--prod`: a flag that parses and then does nothing is worse than
one that is rejected.

**Nothing on Android indexes a file that arrived over adb**, which is the one thing a first run always
surprises someone with. MediaStore learns about a file because the framework tells it when an *app*
writes one; a push goes round that entirely, so the tracks are on the disk and invisible to every
player until something rescans. There is no shell command for it worth relying on — a current Pixel
has no `cmd media` service at all — so the run ends by saying to rescan in the player. It also names the directory as the prefix an
export preset needs: after a music run, exported `.m3u` playlists go at the top of the device directory
with that same path as the preset's music path prefix, which is the phone's version of *mirror music to
the volume root*; after an audiobooks run, the directory is the preset's audiobook path prefix.

**A bare `adb:` means the area's standard Android directory** (`/storage/emulated/0/Music`,
`/storage/emulated/0/Audiobooks`) because every player that reads MediaStore looks in those — which is
what makes a book under `Audiobooks/` be offered as a book rather than as 674 songs. The directory is
never created, for the same reason the disk half never creates its destination: a mistyped path does
not exist, and 86 GB in `/storage/emulated/0/Musik` is a mistake nothing else would report. Those two
directories are also the two prefixes an export preset for the phone holds — the music directory as
its path prefix, the audiobooks directory as its audiobook path prefix — because a chapter's stored
path is relative to the audiobooks area, and a playlist holding one names it under that folder.

Four traps, all of which fail by *succeeding*:

- **adb reads stdin.** A loop driven by `while read` off stdin hands adb the rest of the plan, and the
  loop then finishes after one iteration having copied one directory out of thirteen hundred — and
  reports success. Read the plan on a private descriptor, and feed every `adb` call from `/dev/null`.
- **`NR == FNR` cannot tell "first file" from "empty first file".** With the device side empty — a
  fresh phone, the case the whole thing exists for — awk never reads a line from it, so `NR` and `FNR`
  stay equal into the second file and every source file is filed as already present. Match on
  `FILENAME` instead.
- **A subdirectory sorts *between* two files of its parent** whenever its name falls between theirs:
  `CD 1/` lands between `01 - ….mp3` and `Folder.JPG`, because `0` < `C` < `F`. Sort the manifest by
  *directory then file* as separate columns, or the push loop pays a second `mkdir`-and-push for a
  directory it had already finished and reports it twice.
- **`( cd … && find ) | xargs stat` runs `stat` in the wrong directory.** The subshell ends at the
  pipe, so `stat` is handed relative paths and resolves them where the script was started, reporting
  every file as missing. The subshell has to span the `stat`.

#### macOS ships openrsync, and it is missing flags you will reach for

`/usr/bin/rsync` on a current macOS is **openrsync**, which announces itself as `rsync version 2.6.9
compatible` and is not rsync 3.x. Most of what a sync like this needs is there; the gaps are what
make a recipe copied from anywhere else fail on the first line.

| Flag | | Consequence |
| --- | --- | --- |
| `--modify-window`, `--partial-dir`, `--timeout`, `--contimeout`, `--include`, `--prune-empty-dirs`, `--delete`, `--bwlimit`, `--itemize-changes`, `--stats`, `--whole-file` | present | nothing to work around |
| `--inplace` | present, **refused beside `--partial-dir`** | `option --partial-dir conflicts with --inplace`, as in rsync 3.x. One or the other; `mt sync` keeps the partial directory |
| `--max-delete` | present, **`0` means unlimited** | rsync 3.x reads `0` as "delete nothing"; openrsync deletes everything. Leave `--delete` off instead of passing a zero cap. Reaching a cap exits `25`, as in rsync 3.x |
| `--no-perms`, `--no-owner`, `--no-group` | **missing** | nothing to subtract from `-a`, so build up from `-rt` instead |
| `--info=progress2` | **missing** | `--progress` reports per *file*; an overall figure has to be counted |
| `--dry-run` | **missing** | `-n` works; only the long spelling is absent |
| `--protect-args` | **missing** | a remote path is handed to a shell on the far side, so a space in it arrives re-split into two paths that do not exist. Escape it inside the quotes: `'<host>:/var/media/music/2\ Ohm/'` |
| `--rsh` | **missing** | `-e` accepts a command with options, which is where the ssh keepalives go |
