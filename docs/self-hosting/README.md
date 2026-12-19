# Self-hosting MixTape

MixTape is a self-hosted web app that organises a personal mp3 / audiobook collection and plays it in
the browser. It is designed to run on **one always-on machine you own** — typically a home server —
and to be **reachable from the internet**, so you can send someone a link to a song without giving
them an account.

This guide is the whole path from bare hardware to a public, TLS-secured, invite-only instance.

> **Placeholders.** These docs use `<your-domain>`, `<server-lan-ip>`, and `<lan-subnet>` throughout.
> Substitute your own; nothing here is copy-pasteable without doing so.

## Who this is for

Someone comfortable with a Linux shell, `sudo`, and editing config files. You do not need prior
Laravel, nginx, or PostgreSQL experience — every command is given — but you should be willing to read
what a command does before running it, because some of them are destructive and a few are
security-relevant.

## The order

Do these in sequence. Each assumes the previous is done.

| | Document | What you get |
| --- | --- | --- |
| 1 | [`01-requirements.md`](01-requirements.md) | What hardware/OS/network you need, and the reasoning — read before buying or wiping anything |
| 2 | [`02-host-setup.md`](02-host-setup.md) | A hardened Debian host: LVM, packages, firewall, SSH, Samba, PostgreSQL, TLS on the LAN |
| 3 | [`03-production-deploy.md`](03-production-deploy.md) | The app running on that host, deployable with one command |
| 4 | [`04-going-public.md`](04-going-public.md) | A real domain with its DNS on an API, a port-forward, Let's Encrypt over DNS-01, working transactional mail, off-site backups |
| 5 | [`05-hardening.md`](05-hardening.md) | A web application firewall, a sandboxed php-fpm, kernel settings, and security updates that actually take effect |

**Nothing is reachable from the internet until step 4**, and step 4 has a hard precondition: real
authentication must be working first. Do not open a port before then.

Then there is one document that is **not** a step, because you come back to it rather than through it:

| | Document | What you get |
| --- | --- | --- |
| ↩ | [`commands.md`](commands.md) | The commands you run once the box exists — deploying, rebuilding dev, artisan, measuring ReplayGain, and copying the collection to a USB stick or a phone. Two scripts run on the server; on your workstation it is all `mt`, which assumes **macOS** |

## Two sites, one box

The recommended layout runs **two isolated sites** on the same machine:

| | Path | Database | Reachable | Purpose |
| --- | --- | --- | --- | --- |
| dev | `/var/www/mixtape.dev` | `mixtape_dev` | LAN only | where you break things |
| prod | `/var/www/mixtape.prod` | `mixtape_prod` | public | what people use |

They share the media library on disk (one collection) but nothing else — separate databases, php-fpm
pools, nginx vhosts, and log files. If you only want one site, build the prod one and skip dev.

## Gotchas index

Each of these fails in a way that points somewhere other than its cause. They are explained in
context in the documents above; this is a jump table for when something is already broken.

| Symptom | Cause | Where |
| --- | --- | --- |
| `nginx -t` refuses to reload after adding the prod vhost | Two `default_server` blocks on one port — it must be removed from the dev vhost in the same change | [03](03-production-deploy.md#9-nginx-vhost) |
| The dev site answers from the internet, though the firewall says LAN-only | Once 80/443 are forwarded for prod, the firewall admits everyone to **every** vhost on those ports; it sees a port, not a hostname. Only nginx's own `allow`/`deny` can refuse by site | [02](02-host-setup.md#29-tls-on-the-lan-self-signed) |
| `curl https://<server-ip>/` fails with a TLS error and port 80 sends an empty reply | The catch-all is working: a request that names no site gets nothing. Ask by name with `--resolve <name>:443:<ip>` | [03](03-production-deploy.md#11-verify-on-the-lan--before-any-router-change) |
| An upload, or any multipart request, answers 415 with nothing in Laravel's log | nginx refuses multipart bodies before PHP sees them, because the app takes none. A feature that adds an upload has to change that `map` first | [03](03-production-deploy.md#9-nginx-vhost) |
| ICMP redirects are still accepted although `net.ipv4.conf.all.accept_redirects = 0` | On a non-forwarding host an interface accepts them while **either** `all` **or** its own value is 1. Set the interface (and `default`) too, and check the interface's value rather than the file | [05](05-hardening.md#1-kernel-and-network-settings) |
| The cover cache can only be cleaned by one of the two users after sandboxing php-fpm | `RestrictSUIDSGID=yes` refuses the setgid `chmod` on the cache directory, and the app suppresses that error | [05](05-hardening.md#2-sandbox-php-fpm) |
| With the WAF on server-wide, every page is evaluated twice, every track three times, and audio loses sendfile | ModSecurity-nginx 1.0.3 loses its state on internal redirects (`try_files`, `X-Accel-Redirect`). Enable it only inside `location ~ \.php$` | [05](05-hardening.md#why-only-the-php-location) |
| In detection mode the WAF never logs a match on a stream or download URL | The `X-Accel-Redirect` hand-off discards the transaction before the logging phase. Refusals in blocking mode are logged normally; test those routes by hand once enforcing | [05](05-hardening.md#why-only-the-php-location) |
| The WAF audit log never receives a line, though `nginx -t` passes and the rules match | A directive whose value is column-aligned with extra spaces (`SecAuditLog      /path`) is silently dropped. One space only | [05](05-hardening.md#install) |
| The WAF refuses renaming or deleting a playlist, or every play-queue sync | CRS allows only GET HEAD POST OPTIONS by default. Add PUT, PATCH and DELETE to `tx.allowed_methods` | [05](05-hardening.md#what-the-configuration-decides) |
| A long play queue or playlist answers 400 once the WAF is enforcing | Each JSON array element is an argument, and the limit is 1,000. List the route in `mixtape.conf` (rule 10001) instead of raising the limit | [05](05-hardening.md#what-the-configuration-decides) |
| The WAF audit log holds passwords | The module's sample config logs request bodies for every 4xx, and a failed login is a 4xx. Leave parts `I`/`C` out and exclude the password fields from matching | [05](05-hardening.md#what-the-configuration-decides) |
| The WAF audit log stays empty after rotation while `audit.log.1` keeps growing | ModSecurity holds the file open and nothing reopens it. Rotate with `copytruncate`, and keep the log outside `/var/log/nginx/*.log` | [05](05-hardening.md#install) |
| A patched OpenSSL or libxml2 changes nothing for days | Running daemons keep the old library mapped until they restart; `unattended-upgrades` does not restart them. `needrestart` with `restart = 'a'` does | [05](05-hardening.md#4-patches-that-take-effect) |
| Locked out of `sudo` entirely | A malformed file in `/etc/sudoers.d/`. Always `visudo -c -f` **before** installing | [03](03-production-deploy.md#7-sudoers) |
| Web user can rewrite application code | Deploy ran at `umask 002`; it must be `027` | [03](03-production-deploy.md#6-writable-directories) |
| `nvm: command not found` during deploy | nvm is a shell function and per-user — must be installed *as* the deploy user, and sourced explicitly | [03](03-production-deploy.md#2-nvm--node) |
| A deploy stops at `npm ci` with `ERR current npm version is …` (or `node`) and leaves the site in maintenance | The box's Node or npm is outside `engines` in `package.json`. Every `nvm install` brings its own npm, so upgrade npm after each one — and before deploying a commit that raises `engines`, since the checkout only sees the new range mid-deploy | [03](03-production-deploy.md#2-nvm--node) |
| Dev rebuild dies inside `composer install` / `package:discover` | php-fpm created `bootstrap/cache/*.php` as `www-data:www-data 644`; your user can't overwrite them. Normalize ownership first | [cmd](commands.md#rebuilding-the-dev-site--mixtape-dev-deploy) |
| Icons all render empty | The sprite is gitignored **and** not produced by the Vite build; `npm run icons` is a separate step | [03](03-production-deploy.md#10-first-deploy) |
| Editing `.env` changes nothing | Prod runs from cached config — `config:cache` is mandatory after every `.env` edit | [04](04-going-public.md#step-5--app-production-config) |
| After moving to a new host name, no browser offers anyone's passkey any more | A passkey is bound to the host it was made on, read from `APP_URL`. Passwords still work; everyone adds a passkey again | [04](04-going-public.md#step-5--app-production-config) |
| Mail "sends" successfully but never arrives | Stale config cache still on `MAIL_MAILER=log`, and the log mailer's debug write is discarded if `LOG_LEVEL` is above debug — silent on both ends | [04](04-going-public.md#step-6--transactional-mail) |
| A long `Type=oneshot` job is killed part-way through | Only if you set `TimeoutStartSec` yourself — a oneshot has NO default start timeout, so any ceiling on it is one you imposed | [03](03-production-deploy.md#scheduled-library-scan) |
| Tracks still play unlevelled after `app:replaygain` succeeded | The player reads ReplayGain from the database, and only the next `app:update` moves it there — the changed mtime is what makes the scan re-read a file. Run the scan after measuring by hand | [cmd](commands.md#measuring-replaygain) |
| A night's backup fails with restic's exit code 3, "at least one source file could not be read" | The library scan deletes junk files under `/var/media`, and a file that vanishes while restic reads it leaves the snapshot incomplete. Keep the two timers well apart | [03](03-production-deploy.md#scheduled-library-scan) |
| A restic restore with `--include` restores nothing, and reports no error | `--include` is a **pattern**: `[2006]` in a folder name is a character class. Escape `[` and `]` | [04](04-going-public.md#restore-and-rehearse-it) |
| `restic snapshots` keeps two snapshots from one day after `forget` | The history is shorter than the policy, so `forget` also keeps the oldest snapshot as its period's first. It thins out by itself | [04](04-going-public.md#restore-and-rehearse-it) |
| A restic run fails on a path that does not exist | Deliberate: `CONFIG` fails on a missing path so a renamed file cannot drop out of the backup unnoticed. A box that has not done every step leaves those paths out until it has | [04](04-going-public.md#set-it-up) |
| A scheduled timer never fires on a server that sleeps | `Persistent=true` is what catches up a missed run; without it a nightly scan or weekly prune waits a full period. Why this box uses systemd timers rather than Laravel's scheduler | [03](03-production-deploy.md#scheduled-share-link-prune) |
| `UnsupportedSchemeException` on send | `MAIL_SCHEME` set to something other than `smtp`/`smtps` — leave it unset | [04](04-going-public.md#step-6--transactional-mail) |
| SPF suddenly fails after adding a record | Two SPF TXT records on one domain = permerror. There must be exactly one, with merged includes | [04](04-going-public.md#dns-records) |
| Every deploy fails and leaves the site in maintenance, right after the public name changed | The deploy's health check does not follow redirects: it asks `HEALTH_URL`'s host for the maintenance bypass (302) and then for the page (200), so a `HEALTH_URL` on the old name now gets a 301. Point it at the new host before the old one starts redirecting | [04](04-going-public.md#step-5--app-production-config) |
| A prod deploy passes every artisan step, then fails its health check with a 500 | artisan runs under the CLI's `php.ini`, the site under the pool's — an `open_basedir`, a `disable_functions` entry or an extension only the CLI loads passes the one and breaks the other. The health check is the one step that runs the new code under php-fpm, through the maintenance bypass, so the site stays in maintenance; the pool's error log names the cause | [cmd](commands.md#routine-deploys--mixtape-prod-deploy) |
| ddclient's cache says `status=noconnect` although the A record is right | In ddclient 3.11 the plain `status` field reads that even when every update succeeds; read `status-ipv4` | [04](04-going-public.md#step-1--domain-and-dns) |
| After moving DNS, an old name fails for some visitors only | Their resolver still holds the previous provider's NS records (often 86400 s) and is told what the old zone said — e.g. a CNAME to a DynDNS host already retired. Keep anything the old zone pointed at alive until those expire | [04](04-going-public.md#step-1--domain-and-dns) |
| 429 on a form that validates as you type | Precognition posts to the same route as the submit, so live validation eats the throttle budget | [03](03-production-deploy.md#rate-limiting-and-precognition) |
| `psysh` refuses to start under `artisan tinker` | www-data's home is deploy-owned by design. Give it a private one, a `mktemp -d` made as www-data — never `HOME=/tmp`, where any local account can plant psysh's `config.php` first | [cmd](commands.md#running-artisan-in-production) |
| `storage/logs/laravel.log` missing on prod but present on dev | Different drivers: dev is `single`, prod is `stack`+`daily`, and the daily driver writes `laravel-YYYY-MM-DD.log`. Resolve the newest `laravel*.log` instead of hardcoding | [cmd](commands.md#mt-traps) |
| `cd /var/www/mixtape.prod && sudo …` → "Permission denied" | The `cd` runs as your login user, which cannot traverse the `2750` deploy-owned tree; only the `sudo` after it becomes `www-data`. Don't `cd` — artisan resolves its base path from `__DIR__` | [cmd](commands.md#mt-traps) |
| `sudo -u www-data -s` exits instantly with "account is not available" | `-s` uses the target's login shell, and `www-data`'s is `/usr/sbin/nologin` by design. Name `bash` explicitly | [cmd](commands.md#mt-traps) |
| Password-reset links are sitting in `storage/logs` | `MAIL_MAILER=log` requires `LOG_LEVEL=debug`, which writes every rendered email to disk. Both flip at Step 6 and nothing complains if only one does — Step 9 checks | [04](04-going-public.md#step-9--final-verification) |
| `npm run build` on the server dies with `EACCES … scandir storage/…` | Use **`npm run build-only`** there. `build` runs the linters, and `@vue/eslint-config-typescript` globs the whole project for `.vue` files — walking into `storage`, which belongs to www-data. Both deploy scripts already do this | [03](03-production-deploy.md#10-first-deploy) |
| A migration refuses with "the en_GB.utf8 collation does not exist" | It is a **libc** collation, so the OS must have the locale generated — `locale-gen`, then restart PostgreSQL | [02](02-host-setup.md#26-postgresql) |
| Two installs sort the same library differently | A database created with no explicit `LOCALE` inherits `template1`'s, which is an install-time accident; the app pins the columns it sorts by for exactly this reason | [02](02-host-setup.md#26-postgresql) |
| A query takes hundreds of milliseconds, yet `EXPLAIN ANALYZE` shows its plan nodes finishing in a few | JIT: the planner's estimated cost passed `jit_above_cost`, and the plan's `JIT:` section holds the compile time, paid on every run. Turn it off with `jit = off` in `conf.d` | [02](02-host-setup.md#turn-jit-off) |
| A shell script works on Linux but aborts on macOS with "unbound variable" | macOS ships bash 3.2, where expanding an **empty** array under `set -u` is an error, not an empty expansion | [cmd](commands.md#mt-traps) |
| Piping a remote command's output shows `\r` on every line | `ssh -t` allocates a TTY, which translates LF to CRLF. Allocate one only when stdout is a terminal | [cmd](commands.md#mt-traps) |
| A new zsh completion is ignored even after restarting the shell | oh-my-zsh rebuilds its compdump only when the *fpath string* changes, and adding a file to a directory already on fpath does not change it. Delete `~/.zcompdump*` | [cmd](commands.md#tab-completion-zsh) |
| A completion entry inserts the wrong command but looks right in the list | `_describe` splits on the first **unescaped** colon; colons inside the value must be written `\:` | [cmd](commands.md#tab-completion-zsh) |
| Completing a `--flag` offers nothing, with no error | Candidates starting with `-` need the `options` tag requested; in a nested `_arguments` state `_describe` succeeds while displaying nothing. Use `_wanted options expl … compadd` | [cmd](commands.md#tab-completion-zsh) |
| A custom php-fpm pool's logs grow forever | The stock logrotate entry covers only the master log, not per-pool `error_log`/`slowlog` | [04](04-going-public.md#log-rotation) |
| logrotate silently skips an entry | Its log directory is **group- or other-writable** with a non-root owner, so it needs an `su` line — the refusal is only reported in logrotate's own output. A 0750 directory does not trip this; a 2770 one does | [04](04-going-public.md#log-rotation) |
| Log rotates once, then stays frozen at 0 bytes | `su` dropped to the service user, so the postrotate signal to a root-owned daemon failed with EPERM and it kept writing to the renamed inode. Use `su root <group>` | [04](04-going-public.md#log-rotation) |
| A fail2ban jail bans legitimate users | The nginx access log shows `POST /login → 302` for success *and* failure; match 429s or a dedicated app log channel instead | [04](04-going-public.md#step-7--login-hardening-and-logs) |
| A jail bans at half its configured `maxretry` | The listener is registered twice — Laravel auto-discovers any `handle*` method in `app/Listeners` on top of your explicit wiring | [04](04-going-public.md#a-dedicated-auth-failure-log) |
| Auth log stops feeding the jail after a config tweak | The channel's `level` was env-driven and `LOG_LEVEL` got raised; pin it to a literal | [04](04-going-public.md#a-dedicated-auth-failure-log) |
| A file-based jail reports healthy but never bans | `backend = systemd` inherited from `[DEFAULT]`, so fail2ban watches the journal instead of the log file | [04](04-going-public.md#the-jail) |
| `fail2ban-regex` hits the datepattern on every line but matches none | fail2ban strips the timestamp before applying `failregex`; a regex that includes the timestamp can never match | [04](04-going-public.md#the-jail) |
| fail2ban won't start after adding a jail | Its `logpath` doesn't exist yet — the app creates the auth log lazily, on the first failure | [04](04-going-public.md#the-jail) |
| A jail bans your whole household at once | LAN clients reaching the public URL are hairpinned by the router, so they all arrive as the WAN IP; a LAN CIDR in `ignoreip` never sees them | [04](04-going-public.md#the-jail) |
| Backup silently skips and never alerts | `ConditionPathIsMountPoint=` on the unit — a failed condition *skips* the unit and records success, so `OnFailure=` never fires | [04](04-going-public.md#decisions-worth-understanding) |
| A crash-looping service pushes an alert every few seconds | `OnFailure=` on a `Restart=` service fires on **every** automatic restart under the default `RestartMode=`. Use `RestartMode=direct` plus a start limit, so it fires once, when systemd gives up | [04](04-going-public.md#decisions-worth-understanding) |
| Unmounting the backup drive doesn't fail the database backup | `RequiresMountsFor=` remounts it as a dependency, so the run succeeds. Test with a `/bin/false` drop-in instead | [04](04-going-public.md#verify-it) |
| A backup alert reached the ntfy topic but the phone said nothing | Without Google Play Services a ntfy.sh subscription is fetched only when the app opens. Turn on *Instant delivery* and unrestricted battery use, and test with the screen off | [04](04-going-public.md#alerting) |
| `smartctl -a` shows thousands of NVMe "Error Information Log Entries" | All "Invalid Field in Command": the kernel probing features the drive lacks, not a failing disk. smartd does not alert on them | [04](04-going-public.md#disk-health) |
| Every request over HTTP/3 gets a 403 from the WAF | The CRS allows HTTP versions up to 2.0 (920430), and nginx hands ModSecurity no Host header over HTTP/3 (920280). Switch both off for `HTTP/3.0` in `before-crs.conf` | [05](05-hardening.md#5-http3) |
| HTTP/3 works for a page but a song falls back to HTTP/2; nginx logs `sendmsg() failed (90: Message too long)` | A 1492-byte DSL uplink: the router's ICMP makes the kernel refuse nginx's larger QUIC probes, and nginx drops the connection. `net.ipv4.ip_no_pmtu_disc = 3`. curl may not reproduce it — test with a browser | [05](05-hardening.md#5-http3) |
| The WAF report cannot tell which site an HTTP/3 refusal belongs to | The request reached ModSecurity without a Host. Each vhost names itself in `modsecurity_transaction_id` | [05](05-hardening.md#a-daily-report-of-refusals-that-hit-a-visitor) |
| Every audio stream 500s, and Laravel's log is **empty** | `MIXTAPE_STREAM_INTERNAL_PREFIX` is set but nginx has no matching `internal;` location, so the hand-off redirects to a URI nothing serves, `try_files` bounces it into `index.php`, and nginx refuses that twice. No PHP exception is thrown, so only nginx's error log has it: `rewrite or internal redirection cycle` | [03](03-production-deploy.md#media-hand-off-x-accel-redirect) |
| Every track answers `200` with an empty body | The same prefix is set with **no nginx in front** — `artisan serve` or `php -S` returns the `X-Accel-Redirect` header literally and nothing acts on it. Leave the prefix empty off the real server | [03](03-production-deploy.md#media-hand-off-x-accel-redirect) |
| A feature guarded by an "unset" env var behaves as if it were set | A blank `.env` line (`FOO=`) is an empty **string**, never null, so `=== null` reads it as configured. Guard with `trim((string) config(…)) === ''`, as the library-area paths do | [03](03-production-deploy.md#media-hand-off-x-accel-redirect) |
| Not sure whether nginx or PHP served a track | Read the `ETag`: PHP's is a content hash, nginx's is `"<hex-mtime>-<hex-size>"` beside its own `Last-Modified`. `Content-Length` is real on both paths and tells you nothing | [03](03-production-deploy.md#media-hand-off-x-accel-redirect) |
| One track 404s over the hand-off but plays fine through PHP | nginx **URL-decodes** the `X-Accel-Redirect` target, so each path segment must be `rawurlencode`d — an unencoded `#` truncates the path at the fragment | [03](03-production-deploy.md#media-hand-off-x-accel-redirect) |
| A request straight to `/internal-media/...` returns the file | The `internal` keyword is missing from the location, which publishes the whole library without auth. It must 404 | [03](03-production-deploy.md#media-hand-off-x-accel-redirect) |
| A page that loads many images floods the console with 429s — covers, the audio stream, even `/favicon.ico` | **`limit_conn` counts HTTP/2 STREAMS, not TCP connections.** With `http2 on` a browser multiplexes every request over one connection, so a page asking for 30 thumbnails has 30 "connections". A limit sized for HTTP/1.1's ~6-per-host is then below a single page load. Bound streams with `http2_max_concurrent_streams` (excess is *queued* by the client, not refused) and keep `limit_conn` above that ceiling | [03](03-production-deploy.md#the-nginx-limits-and-why-there-are-three-of-them) |
| Working out whether nginx's rate limit or its connection limit refused a request | A **static** file getting 429 rules out `limit_req` — those only guard the PHP location. Definitively: the error log names the zone, `limiting requests … by zone "…"` vs `limiting connections by zone "…"` | [03](03-production-deploy.md#the-nginx-limits-and-why-there-are-three-of-them) |
| An nginx config edit appears to do nothing — `nginx -t` passes, `systemctl reload` says "Reloaded", behaviour is unchanged | A shared-memory zone's KEY cannot be changed by a reload (`limit_req "x" uses the "$a" key while previously it used the "$b" key`). The master refuses the config and keeps the old workers. `nginx -t` passes because it tests in a fresh process; systemd reports success because it only sees the signal sent. **Rename the zone**, or restart. Verify with `ps -o pid,lstart -C nginx` — new workers or it did not happen | [03](03-production-deploy.md#the-nginx-limits-and-why-there-are-three-of-them) |
| A `map` regex containing `{n}` is a parse error | nginx requires quoting for any value containing `{` or `}` — `"~^/…/[0-9a-f-]{36}/cover$"` | [03](03-production-deploy.md#the-nginx-limits-and-why-there-are-three-of-them) |
| A sync to a USB stick appears to hang after the last file | Not the copy — an `xattr -rc` pass over the tree, which takes minutes on twelve thousand entries and removes nothing that deleting the `._` sidecars has not already removed. On FAT the sidecar **is** where the attribute is stored | [cmd](commands.md#how-mt-sync-decides-things) |
| `--mirror` wants to delete every file with an accent in its name | macOS writes filenames to FAT **decomposed** while the server stores them precomposed. Lookups are normalisation-insensitive so copies are fine; a directory listing is not, so rsync calls a correctly-copied file extraneous. Probe the volume and refuse to mirror | [cmd](commands.md#how-mt-sync-decides-things) |
| A `set -e` script dies silently right after reading a state file | `read` returns non-zero when it hits EOF without its delimiter — having already assigned every field. A file with no trailing newline therefore kills the script with no message. `read … || true` | [cmd](commands.md#how-mt-sync-decides-things) |
| `awk: towc: multibyte conversion failure` while filtering rsync's output | rsync escapes *some* non-ASCII bytes in a filename as `\#NNN` and passes others raw, so its itemized output is not valid UTF-8. Harmless but deafening — run the filter under `LC_ALL=C` | [cmd](commands.md#how-mt-sync-decides-things) |
| A handful of albums arrive on the stick with no cover art | rsync's filter patterns are **case-sensitive** while the app's extension match is not, so `--include='*.jpg'` silently skips a `.JPG`. Write the globs as character classes | [cmd](commands.md#how-mt-sync-decides-things) |
| Every rsync to a USB stick re-copies the whole library | FAT records mtimes to a two-second granularity, so without `--modify-window=1` every file looks changed on every run — and nothing reports a problem | [cmd](commands.md#how-mt-sync-decides-things) |
| A sync to a USB stick crawls at ~2 MB/s, though the stick writes at 30+ and the network idles | rsync's delta algorithm reads each old copy back off the stick and rebuilds the file beside it — a saving on the wire, where nothing was short. Send whole files (`--whole-file`; `mt sync` does) | [cmd](commands.md#how-mt-sync-decides-things) |
| After the clocks change, a sync to a USB stick wants to re-copy every file | FAT stores local wall-clock time with no zone, and macOS reads it with the offset in force *now*, so every file written in the other season is exactly an hour off at the same size. Widening the window would also hide same-size re-tags; write the server's time onto files off by exactly the zone's shift (`mt sync` does, before the plan) | [cmd](commands.md#how-mt-sync-decides-things) |
| A `set -e` script leaves thousands of `._` sidecars on a stick and never prints its summary | `.Spotlight-V100` and `.Trashes` refuse to be read, so `find` and `du` exit 1 after doing their job; under `pipefail` the count assigned from them ends the run with the message in `/dev/null`. `{ find … \|\| true; } \| wc -l` | [cmd](commands.md#how-mt-sync-decides-things) |
| A car head unit lists thousands of 4 KB phantom tracks | macOS spills the extended attribute it stamps on files it creates into a `._` AppleDouble sidecar, because FAT cannot store one. An `--exclude` cannot stop it — they are created on the destination, not sent from the source — and `dot_clean` does not finish the job | [cmd](commands.md#how-mt-sync-decides-things) |
| Tracks copied to a phone are on the disk and invisible to every player | Nothing on Android indexes a file that arrived over `adb push` — MediaStore is told when an **app** writes a file, and a push goes round that. Rescan in the player; there is no shell command for it worth relying on | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| A phone plays an accented track when browsed to, but a playlist skips it as unplayable | macOS's SMB client lists names **decomposed** and `adb push` names the device file after the string it is given, so a library copied off the share's listing does not match the precomposed paths an exported `.m3u` carries. Push precomposed names (`mt sync` does). A phone already holding decomposed names cannot be fixed by renaming — its storage is casefolded and the kernel's name cache defeats a rename — so delete those folders and push again | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| `adb push` off the Mac's SMB mount fails `cannot stat '…ō…'`, though the file is on the share and every other accented name copies | macOS's SMB client opens a share's file reliably only by the spelling it **listed** (decomposed); the precomposed spelling resolves for Latin-1 accents and not for `ō`, while Samba compares bytes. Open the listed path and give `adb push` the precomposed name as an explicit destination (`mt sync` does) | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| `adb push` to a phone fails `Operation not permitted` (or a reset connection) on one album, every attempt, and the whole folder stays missing | A name holds `" * : < > ? \| \` — macOS's SMB client lists the private-use character the server stores (U+F025 for `?`) as the ASCII one, and Android's shared storage refuses those in a file name. Push the server's private-use spelling (`mt sync` does); it is also what an exported `.m3u` names | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| Copying the library to a phone runs at ~2.5 MB/s, and a test copy was fast | A mounted Android device (MacDroid, gvfs-mtp, any File Provider) against ~33 MB/s for `adb push` on the same cable. The short test lies because the File Provider caches it and returns before the device has the data | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| `adb push --sync` re-pushes files the device already has, identically | It compares timestamps alone, file by file inside the push, so there is no plan to count or weigh against the free space. List each side once and compare **size and modification time** — and rsync is not an option either, because it cannot address an adb device and cannot trust a File Provider mount's mtimes | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| A phone sync never sends a re-tagged file, though the phone's copy is out of date | A tag rewritten inside its ID3 padding keeps the file's size, and ReplayGain's first run does that to most of a library, so a plan by size alone never sees it. Compare the modification time too, in either direction — `adb push` gives the device copy the source's time (`mt sync` does) | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| A phone sync that re-sends most of the library is refused for want of space | Free space weighed by the bytes sent. A replaced copy only needs what the file grew by; weigh what the run adds (`mt sync` does) | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| A transfer loop copies one directory out of thirteen hundred and reports success | `adb` reads stdin, so a `while read` loop off stdin hands it the rest of the plan. Read on a private descriptor and give every `adb` call `</dev/null` | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| An awk diff against an empty file treats every line of the *other* file as already seen | `NR == FNR` cannot distinguish "first file" from "empty first file", so a fresh device transfers nothing and exits 0. Match on `FILENAME` | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| One album is pushed twice, and the summary counts more directories than there are | A byte-wise sort puts a subdirectory **between** two files of its parent (`CD 1/` between `01 - ….mp3` and `Folder.JPG`). Sort by directory and file as separate columns | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| `( cd dir && find ) \| xargs stat` says every file is missing | The subshell ends at the pipe, so `stat` resolves the relative paths where the script was started. The subshell has to span the `stat` | [cmd](commands.md#the-adb-transport--filling-a-phone) |
| `rsync: unknown option --no-perms` (or `--info=progress2`, `--dry-run`) on macOS | macOS ships **openrsync**, which reports itself as "rsync version 2.6.9 compatible" and is not rsync 3.x. Build up from `-rt` rather than subtracting from `-a`; `-n` exists where `--dry-run` does not | [cmd](commands.md#macos-ships-openrsync-and-it-is-missing-flags-you-will-reach-for) |
| A `--max-delete=0` meant to forbid deletions deletes everything | rsync 3.x reads `0` as "delete nothing"; macOS's openrsync reads it as no limit at all. Leave `--delete` off instead | [cmd](commands.md#macos-ships-openrsync-and-it-is-missing-flags-you-will-reach-for) |
| A remote path containing a space arrives as two paths that do not exist | rsync hands the remote path to a shell on the far side, and openrsync has no `--protect-args`. Escape the space inside the quotes | [cmd](commands.md#macos-ships-openrsync-and-it-is-missing-flags-you-will-reach-for) |

## What this guide does not cover

- **Restoring or migrating an existing collection.** Point `/var/media` at your files; the scan chain
  builds the database from them.
- **High availability, clustering, or containers.** This is a single-box design on purpose.
- **Anything specific to the author's server.** Host-specific notes are deliberately kept out of this
  repository.
