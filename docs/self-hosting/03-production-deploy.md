# 3 — Production deploy

> Getting MixTape onto the host and deployable with one command. Everything here is **LAN-only** — no
> router change, no domain needed. At the end the site answers on the host's IP.
>
> Config files referenced as `$SRC/...` ship with the repo in [`files/`](files/). Once the code is
> cloned (step 4) they are on the box at `/var/www/mixtape.prod/docs/self-hosting/files`.

## The deploy model, in one paragraph

A dedicated **`mixtape-deploy`** system user owns and deploys the checkout. `composer install` and
`npm ci` execute a great deal of third-party install code — npm postinstall hooks especially — so they
run unprivileged: a compromised dependency gets a directory, not the machine. The web user `www-data`
can **read and execute** the code but never write it, so a compromised web process cannot rewrite the
app. Exactly two operations need privilege, and both are individually allowlisted in `sudoers`.

```
/var/www/mixtape.prod        mixtape-deploy:www-data   dirs 2750 / files 640
  storage/, bootstrap/cache  www-data:www-data         dirs 2770   (both write)
  .env                       mixtape-deploy:www-data   640
```

## 1. The deploy user

```bash
sudo adduser --system --group --shell /bin/bash --home /home/mixtape-deploy mixtape-deploy
sudo adduser mixtape-deploy www-data          # group-write on storage/
id mixtape-deploy
```

`--system` means no password and no aging, so the account cannot be logged into directly — you reach
it only through `sudo -u mixtape-deploy`. It gets no SSH key, so it is not reachable from the network
at all. (A CI runner would need one; that is a later problem.)

## 2. nvm + Node

nvm is **per-user**, so this must run as `mixtape-deploy`. Running `sudo nvm install` as root installs
into root's home, which the deploy script never looks at — a confusing failure, because `node -v`
works fine for you and not for the deploy.

```bash
# Check for a current nvm release tag first:
#   gh api repos/nvm-sh/nvm/releases/latest --jq .tag_name
sudo -u mixtape-deploy -H bash -c 'curl -o- https://raw.githubusercontent.com/nvm-sh/nvm/<tag>/install.sh | bash'

# Install the Node version the repo pins in .nvmrc.
sudo -u mixtape-deploy -H bash -c 'export NVM_DIR=/home/mixtape-deploy/.nvm; . $NVM_DIR/nvm.sh; nvm install && nvm alias default node && node -v'
```

> Note the shape: `sudo -u mixtape-deploy -H bash -c '…'`, **not** `sudo -u mixtape-deploy nvm …`.
> nvm is a shell function, not a binary — it does not exist until `nvm.sh` is sourced — and `-H` is
> what points `$HOME` at the deploy user's home.

**npm comes with Node, and can be older than the repo asks for.** `package.json` names a range in
`engines.npm`, and the `preinstall` hook refuses any npm outside it, so the first `npm ci` would stop
there. Once the checkout exists (step 4), upgrade npm from inside it — the range is read out of
`package.json`, so the command never needs editing:

```bash
sudo -u mixtape-deploy -H bash -c 'cd /var/www/mixtape.prod && export NVM_DIR=/home/mixtape-deploy/.nvm; . $NVM_DIR/nvm.sh; nvm use && npm install --global "npm@$(node -p "require(\"./package.json\").engines.npm")" && npm -v'
```

**Upgrading Node later** needs no change to the deploy script: bump `.nvmrc` and `engines.node` in the
repo, then re-run `nvm install` (no argument) as the deploy user from inside the checkout. Both
`nvm install` and the script's `nvm use` read `.nvmrc`, so the repo stays the single source of truth.
**Every Node that nvm installs brings its own npm**, so follow `nvm install` with the npm upgrade
above, or the next deploy runs on the bundled one.

**A commit that raises `engines` needs the new versions on the box before it is deployed.** The
checkout only takes the new `package.json` during the deploy, and the deploy is what fails without
them: `npm ci` stops at the `preinstall` hook, by which point the site is already in maintenance
mode — which a failed deploy deliberately leaves on. So install them by name first, as the deploy
user: `nvm install <version>` for Node, `npm install --global npm@<range>` for npm.

## 3. Database

Generate the password and create the role inside one root shell, so the secret never passes through
your shell history or shows up in `ps` output:

```bash
sudo -i bash <<'EOF'
set -e
umask 077
openssl rand -base64 32 | tr -d '\n' > /root/mixtape-prod-db.pw
chmod 600 /root/mixtape-prod-db.pw
PW=$(cat /root/mixtape-prod-db.pw)
su - postgres -c "psql -v ON_ERROR_STOP=1" <<SQL
CREATE ROLE mixtape_prod LOGIN PASSWORD '$PW';
CREATE DATABASE mixtape_prod OWNER mixtape_prod ENCODING 'UTF8';
SQL
EOF
```

The outer heredoc is quoted so nothing expands in *your* shell; the inner one is unquoted so `$PW`
expands inside the root shell. base64 output contains no quote characters, so it cannot break the SQL
literal.

Verify the role exists **and can log in over TCP** — the app connects to `127.0.0.1`, so a
`pg_hba.conf` permitting only peer authentication fails here rather than much later during `migrate`:

```bash
PGPASSWORD=$(sudo cat /root/mixtape-prod-db.pw) \
  psql -h 127.0.0.1 -U mixtape_prod -d mixtape_prod -c 'SELECT current_user, current_database()'
```

## 4. Clone the code

```bash
cd /tmp        # mixtape-deploy cannot read your home directory; running from
               # there makes git and nvm emit "failed to restore working directory"
sudo install -d -o mixtape-deploy -g www-data -m 2750 /var/www/mixtape.prod
sudo -u mixtape-deploy bash -c 'umask 027; git clone <repo-url> /var/www/mixtape.prod'
```

Cloning **as the deploy user** is what makes the tree deploy-owned from the start — there is no
`chown -R` fixup anywhere in this runbook, by design. `umask 027` matches the deploy script, so the
checkout is group-readable by `www-data` but not group-writable.

```bash
SRC=/var/www/mixtape.prod/docs/self-hosting/files
```

## 5. `.env`

```bash
sudo install -m 640 -o mixtape-deploy -g www-data $SRC/env.prod.template /var/www/mixtape.prod/.env
sudo -u mixtape-deploy nano /var/www/mixtape.prod/.env      # fill the placeholders
```

Leave `APP_URL` as a placeholder for now — step 11 verifies over the IP, and
[`04-going-public.md`](04-going-public.md) swaps in the real host.

## 6. Writable directories

Everything else is read-only to the web user; only these two trees are not.

```bash
sudo chown -R www-data:www-data /var/www/mixtape.prod/storage /var/www/mixtape.prod/bootstrap/cache
sudo find /var/www/mixtape.prod/storage /var/www/mixtape.prod/bootstrap/cache -type d -exec chmod 2770 {} +
```

Mode `2770` is setgid + group-write **on the directories**: `www-data` writes logs, cache and compiled
views at runtime, and `mixtape-deploy` (a member of `www-data`) can create the icon sprite under
`storage/app/public/`. The setgid bit makes new entries inherit the `www-data` group.

> ⚠️ **The deploy script runs at `umask 027`, and this is load-bearing.** Files come out 640, dirs
> 750 — group-*readable*, never group-writable. At `umask 002` the checkout would be 664 with group
> `www-data`, meaning **the web user could rewrite production code**, which is the entire thing this
> model exists to prevent. If you change the umask, you have removed the protection.

## 7. sudoers

```bash
sudo visudo -c -f $SRC/mixtape-deploy.sudoers        # syntax-check BEFORE installing
sudo install -m 440 -o root -g root $SRC/mixtape-deploy.sudoers /etc/sudoers.d/mixtape-deploy
sudo -u mixtape-deploy sudo -l                       # confirm: exactly two rules
```

> ⚠️ **Always `visudo -c` first.** A malformed file in `/etc/sudoers.d/` can lock you out of `sudo`
> entirely, and recovering means a root shell you may not have.

The two allowlisted operations are reloading php-fpm and running artisan as `www-data`. Note that the
artisan rule permits `artisan tinker`, i.e. arbitrary code execution as the web user — that is not an
escalation, because `mixtape-deploy` already writes the code `www-data` executes. It is deliberately
not a path to root.

## 8. php-fpm pool

```bash
sudo install -m 644 $SRC/mixtape-prod.pool.conf /etc/php/8.4/fpm/pool.d/mixtape-prod.conf
sudo install -m 644 $SRC/mixtape-prod-downloads.pool.conf /etc/php/8.4/fpm/pool.d/mixtape-prod-downloads.conf
sudo install -d -o www-data -g www-data -m 700 /var/lib/php/sessions/mixtape-prod
sudo install -d -o www-data -g www-data -m 750 /var/log/php
sudo php-fpm8.4 -t                        # config test
sudo systemctl restart php8.4-fpm
ls -l /run/php/mixtape-prod*.sock         # both must exist, www-data:www-data 0660
```

An isolated pool means a production worker crash or slow-log flood cannot affect the dev site, and
vice versa. Dev keeps the default `[www]` pool.

**Two pools for prod, not one.** The album and audiobook zips are built while the reader downloads
them, so each one holds a worker for the whole transfer: a gigabyte over a slow line outlasts the web
pool's 300-second `request_terminate_timeout`, which would cut the download off. They go to
`mixtape-prod-downloads` instead (the map `$mx_php_pool` in `mixtape-limits.conf`, step 9): a timeout
of hours, at most three workers, none running while nobody downloads. The web pool keeps its short
guard, and a few downloads cannot take the workers the pages need. A fourth download at once waits
for a free worker.

The pool also switches off what the app never uses: file uploads, PHP's upload-progress tracking,
and the shell-execution functions. It sizes `post_max_size` to the largest body the app accepts.
The pool file's comments give the reason for each.

## 9. nginx vhost

```bash
sudo install -m 644 $SRC/mixtape-limits.conf /etc/nginx/conf.d/mixtape-limits.conf
sudo install -m 644 $SRC/mixtape-hardening.conf /etc/nginx/conf.d/mixtape-hardening.conf
sudo install -m 644 $SRC/mixtape-catchall.nginx.conf /etc/nginx/sites-available/mixtape-catchall
sudo install -m 644 $SRC/mixtape.prod.nginx.conf /etc/nginx/sites-available/mixtape.prod
sudo nano /etc/nginx/sites-available/mixtape.prod    # replace <your-domain>
sudo ln -s /etc/nginx/sites-available/mixtape-catchall /etc/nginx/sites-enabled/
sudo ln -s /etc/nginx/sites-available/mixtape.prod /etc/nginx/sites-enabled/
```

The rate-limit zones **must** live in `conf.d/` (the `http` context) — `limit_req_zone` and
`limit_conn_zone` are invalid inside a `server{}` block. Defining a zone costs nothing until a server
block references it. The same file holds the `map` that picks the php-fpm pool by route.
`mixtape-hardening.conf` is there for the same reason. It holds the `map` the
prod vhost uses to refuse multipart bodies with a 415 (the app takes no uploads, so only an attack
sends one), plus the TLS cipher and session settings every vhost inherits.

**Stop nginx naming its version.** The `Server` header and nginx's own error pages carry it,
which tells a scanner which advisories to try and nobody else anything. The switch is already in
Debian's `/etc/nginx/nginx.conf`, commented out — uncomment it there rather than adding it to a
`conf.d/` file, because a second `server_tokens` in the `http` context is a duplicate-directive
error:

```bash
sudo sed -i 's/^\(\s*\)# *server_tokens off;/\1server_tokens off;/' /etc/nginx/nginx.conf
grep -n 'server_tokens' /etc/nginx/nginx.conf    # one line, not commented out
```

After the reload at the end of this step, `curl -sI https://<your-domain>/ | grep -i '^server:'`
answers `server: nginx` with no version.

> ⚠️ **The `default_server` swap.** The **catch-all** takes the `default_server` flag, so it must come
> **off the dev vhost in the same change**. Two `default_server` blocks on one port is a hard nginx
> error and `nginx -t` will refuse to reload, leaving you with neither site updated. Production never
> holds the flag. A request that names no site this box serves (a bare IP, an unknown `Host`, no SNI)
> gets a closed connection on port 80 and a refused handshake on 443. Address-range scanners
> therefore never see the app, or the certificate that would name it.

In the dev vhost ([`files/mixtape.dev.nginx.conf`](files/mixtape.dev.nginx.conf)), remove
`default_server` from **all four** listen lines:

```nginx
listen 80 default_server;           ->  listen 80;
listen [::]:80 default_server;      ->  listen [::]:80;
listen 443 ssl default_server;      ->  listen 443 ssl;
listen [::]:443 ssl default_server; ->  listen [::]:443 ssl;
```

```bash
sudo nginx -t && sudo systemctl reload nginx
```

Consequence worth knowing: afterwards, an unmatched `Host` header or a bare-IP request lands on
**neither** site. To reach one, ask for it by name — `curl --resolve <name>:443:<ip>`, never
`curl https://<ip>/`.

### Media hand-off (`X-Accel-Redirect`)

The vhost ships two `internal;` locations, and they are the least obvious thing in it. Getting them
wrong breaks *every track* while leaving Laravel's log completely empty, so it is worth understanding
before you touch either half.

```nginx
location /internal-media/music/      { internal; alias /var/media/music/; }
location /internal-media/audiobooks/ { internal; alias /var/media/audiobooks/; }
```

**What it does.** `SongStreamController` answers the stream route two ways, chosen by
`MIXTAPE_STREAM_INTERNAL_PREFIX`. Empty or absent → PHP sends the file itself. Non-empty → it answers
with an **empty body** plus `X-Accel-Redirect: /internal-media/music/<path>`, and nginx serves the
bytes from the matching location.

**Why bother.** Streaming a large collection through php-fpm holds one worker for the entire length of
every song, and a pool has only so many workers — a handful of listeners can starve the site of the
workers it needs to render pages. On the hand-off path PHP is free the moment the header is written.
nginx also answers HTTP `Range` natively, which is what makes dragging the player's timeline work.

**Why `internal` is not optional.** It makes these locations unreachable from outside — a request
straight to `/internal-media/...` is a 404 — so the authorization check in the controller cannot be
bypassed by guessing the path. Drop the keyword and you have published your entire media library
without auth.

> ⚠️ **The order is load-bearing.** Install the locations and **reload nginx first**, then set the
> `.env` value. In between — prefix set, locations missing — every stream 500s.

```bash
sudo nginx -t && sudo systemctl reload nginx
# Prove `internal` works before flipping anything. This needs no session:
curl -o /dev/null -w '%{http_code}\n' https://<your-domain>/internal-media/music/   # expect 404
```

A `404` is the pass. A `500` means the keyword did not take and the request fell through to
`try_files` — fix that before going near the `.env`.

**Production caches its config**, so editing `.env` alone changes nothing. Either add the key *before*
a deploy — the deploy script runs `optimize:clear` then `config:cache` anyway, so it costs nothing — or
run those two by hand afterwards. This is the same trap that makes a mail-setting edit look ignored.

**Four ways to get it wrong, none of which looks like the others:**

| Symptom | Cause |
|---|---|
| **500** on every stream, **nothing** in Laravel's log | Prefix set, no matching `internal;` location (or a mistyped `alias`). nginx redirects to a URI nothing serves, `location /` catches it, `try_files` bounces it into `index.php`, and nginx refuses to redirect there twice: `rewrite or internal redirection cycle` in **nginx's** error log. No PHP exception is thrown, which is why the app log stays silent. |
| **200 with an empty body**, `Content-Type: audio/mpeg` | Prefix set with no nginx in front at all (`artisan serve`, `php -S`). Nothing interprets the header, so the browser is handed it literally. Leave the prefix empty off the real server. |
| A stream 500s the moment you *blank* the key | A blank `.env` line is an empty **string**, never `null`, so a `=== null` guard reads it as *configured*. Guard with `trim((string) config(…)) === ''`, as the library-area paths do — and use that idiom for any env-driven flag. |
| A path with `#`, `&` or an umlaut 404s while its neighbours play | nginx **URL-decodes** the redirect target, so every segment must be `rawurlencode`d on the way out. An unencoded `#` truncates the path at the fragment. The controller does this; a hand-built URI would not. |

**Which side actually served a track?** Read the `ETag`. PHP's is Symfony's `setAutoEtag()` content
hash; nginx's static handler writes `"<hex-mtime>-<hex-size>"` beside its own `Last-Modified`, and the
size decodes to the file's real byte count. `Content-Length` is **not** a discriminator — it is a real
byte count either way.

**The dev box wants this too**, even though performance there is irrelevant: it is the only machine
where the accelerated path can be rehearsed, since a workstation running `php -S` has no nginx to
interpret the header. [`files/mixtape.dev.nginx.conf`](files/mixtape.dev.nginx.conf) ships the same
block. Rehearsing it there is how these failure modes stop being production discoveries.

### Security headers

All `add_header` directives live in the `server{}` block on purpose. A single `add_header` inside any
`location{}` **drops every inherited header for that location** — nginx's header-inheritance trap, and
a very easy way to ship a site whose CSP silently does not apply to its own PHP responses.

**The Content-Security-Policy is not among them: the app sends it.** Its middleware
(`App\Http\Middleware\ContentSecurityPolicy`) mints a script nonce per request, which nginx cannot do,
so the inline pre-paint theme script runs without `script-src 'unsafe-inline'` and every other inline
script is refused. Only `style-src` keeps `'unsafe-inline'`, for the inline styles Vue writes. A second
policy from nginx would apply on top of the app's — the stricter of two wins — so it could only ever be
a copy to keep in step; the shipped vhost sends none. The prerendered maintenance page never reaches the
app, so it has no policy.

The policy starts **report-only**: browsers log in the console what it would block and nothing breaks.
Use the site for a few days with the console open — every page, a stream, a download, a share link —
then set `CSP_ENFORCE=true` in `.env` and `config:cache`, the same detection-first rollout as the WAF
([`05`](05-hardening.md#3-a-web-application-firewall)).

> **The player needs no CSP widening.** It is a native `<audio>` whose `src` is a same-origin route,
> which `media-src 'self'` already allows; a `blob:` source would only be needed by a library that
> wraps audio in a MediaSource. The end-to-end suite runs every spec under the app's policy, enforced,
> and one of them plays a track — so a change that would block playback fails there first.

## 10. First deploy

The deploy script is installed **outside** the git tree on purpose: it `git reset --hard`s the
checkout, and bash reads scripts incrementally, so a script that rewrites itself mid-execution can
jump to garbage.

Set `APP_KEY` first. `artisan key:generate` cannot run yet — it needs `vendor/`, which the deploy
creates — and deploying without a key fails at `migrate`. The key is just 32 random bytes, so set it
directly and skip the chicken-and-egg:

```bash
sudo -u mixtape-deploy bash -c 'sed -i "s|^APP_KEY=.*|APP_KEY=base64:$(openssl rand -base64 32)|" /var/www/mixtape.prod/.env'
sudo grep -c '^APP_KEY=base64:' /var/www/mixtape.prod/.env      # expect 1
```

(Written inside the subshell so the key never reaches your shell history.) Then:

```bash
sudo install -m 750 -o root -g mixtape-deploy $SRC/mixtape-prod-deploy.sh /usr/local/bin/mixtape-prod-deploy
sudo -u mixtape-deploy /usr/local/bin/mixtape-prod-deploy
```

This takes several minutes: composer, `npm ci`, type-check, Vite build, icon sprite, migrations.

> ⚠️ **The icon sprite is a separate build step.** It is gitignored *and* not produced by the Vite
> build. The deploy script runs `npm run icons` for exactly this reason — skip it and every icon in
> the app renders empty, with no error anywhere.

> ⚠️ **On a server, build with `npm run build-only`, never `npm run build`.** Both deploy scripts
> already do, for two independent reasons. `build` runs the linters with `--fix`, which MUTATES
> tracked source on the deployed copy. And it cannot finish anyway:
> `@vue/eslint-config-typescript` globs the entire project for `.vue` files — it has to read each
> one to learn whether its script block is TypeScript — so it walks into `storage`, which belongs
> to www-data, and the run dies with
> `EACCES: permission denied, scandir …/storage/inertia-devtools` before linting a single file.
>
> ESLint's own `ignores` cannot prevent that walk: the package resolves those patterns to
> absolute paths, and fast-glob matches its `ignore` list against entries relative to its cwd, so
> they never match. Lint on a workstation and in CI, where the whole tree is readable; the server
> only needs the compiled assets.

Create yourself an account (registration is invite-only):

```bash
sudo -u www-data /usr/bin/php /var/www/mixtape.prod/artisan app:invite
```

> **Do not seed production.** `db:seed` creates a known test account with a published password, which
> must never exist on an internet-facing box. Use a real invite.
>
> Until mail is configured ([`04-going-public.md`](04-going-public.md#step-6--transactional-mail)),
> the invite link lands in `storage/logs/laravel-*.log` rather than an inbox. Read it from there.

Once you have registered, make your account an **admin**, so you can invite everybody else from
the dashboard instead of the shell. Every account starts as a listener, and this command is the
only thing that grants the role:

```bash
sudo -u www-data /usr/bin/php /var/www/mixtape.prod/artisan app:role <your-login-name> admin
```

## 11. Verify on the LAN — before any router change

Ask for the site **by name**. The catch-all answers a bare IP with nothing, so the first two lines
below are the ones that prove it is doing so:

```bash
curl -skI https://<server-lan-ip>/ ; echo "exit $?"             # handshake refused: curl exit 35
curl -sI  http://<server-lan-ip>/  ; echo "exit $?"             # empty reply: curl exit 52

R="--resolve <your-domain>:443:<server-lan-ip> --resolve <your-domain>:80:<server-lan-ip>"
curl -skI $R https://<your-domain>/ | head -1                   # 200
curl -sI  $R http://<your-domain>/  | head -1                   # 301 -> https
curl -skI $R https://<your-domain>/ | grep -iE 'content-security|x-frame|x-content|referrer'
curl -skI $R https://<your-domain>/ | grep -i '^server:'        # "nginx", no version
curl -sk  $R -o /dev/null -w '%{http_code}\n' -F probe=1 https://<your-domain>/   # 415
sudo tail -n 40 /var/log/nginx/mixtape.prod.error.log
sudo tail -n 40 /var/log/php/mixtape-prod.error.log
```

(Under zsh, `$R` does not word-split. Write the two `--resolve` flags out in full there.)

Confirm the ownership model actually holds — this is the check that catches a wrong umask:

```bash
sudo -u www-data test -w /var/www/mixtape.prod/public/index.php \
  && echo "BAD: web user can write code" || echo "OK: code read-only to www-data"
sudo -u www-data test -w /var/www/mixtape.prod/storage \
  && echo "OK: storage writable" || echo "BAD: storage not writable"
```

Then in a browser (accept the self-signed warning): log in with your invite, switch language, toggle
the theme, open the dashboard. **Watch the devtools console for CSP violations** — this is the first
time the full policy runs against the app. Fix anything blocked here, not after exposure.

## Day to day

The box is built at this point, and what you run from here on is a different subject: deploying a
change, rebuilding dev, running artisan against either site, copying the collection onto a disk.
Those four scripts are documented together in [`commands.md`](commands.md) — two of them run on the
server and two on your workstation, which is the distinction that matters most when something goes
wrong.

The rest of this page is the machinery that then runs without you: the rate limits in front of the
app, and the scheduled jobs.

## Rate limiting and Precognition

Worth understanding before you tune any throttle, because the interaction is not obvious.

The auth forms use **Inertia Precognition** for live validation, which posts to the *same route* as
the real submit. Under a flat `throttle:6,1`, validation traffic and the actual submission share one
budget: typing consumes the allowance the submit needs, and an honest user gets a 429 partway through
a password reset.

Two different fixes, depending on what the route does:

- **Routes that only change state** (e.g. consuming a password-reset token) can simply have a generous
  limit — they are gated by the token itself, so a tight throttle buys little.
- **Routes that send mail** (forgot-password, resend-verification) must keep a tight *send* budget,
  because that limit is what stops someone flooding a victim's inbox. Split on
  `$request->isPrecognitive()` instead: a high limit for the no-op validation requests, the original
  low limit for real submissions. See `auth-mail` in `app/Providers/FortifyServiceProvider.php`.

### The nginx limits, and why there are three of them

nginx applies **two entirely different limits** here, and the first thing to know is how to tell them
apart — because they fail identically from the browser's side, as a 429.

#### `limit_conn` counts HTTP/2 streams — read this one first

This one takes whole pages down. The vhost runs `http2 on`, and under HTTP/2 a browser opens **one**
TCP connection and multiplexes every request over it — but nginx's `limit_conn` counts each **stream**
as a connection. So a page that asks for thirty cover thumbnails has thirty "connections" as far as
the directive is concerned.

The tempting limit is a low one, on the reasoning that "a browser opens ~6 connections per host".
That is true under HTTP/1.1 and false the moment http2 is on, and it puts the ceiling *below what a
single page load needs*: a queue page asking for a cover per row will see nginx refuse a hundred of
them, the audio stream, and `/favicon.ico`.

**That last one is the diagnostic.** A static file cannot be refused by `limit_req` — those live only
in `location ~ \.php$`. If something outside PHP is 429ing, it is `limit_conn`. Definitively, the
error log names the zone and the kind:

```bash
grep -o 'limiting \(requests\|connections\).* by zone "[a-z_]*"' /var/log/nginx/mixtape.prod.error.log \
  | sort | uniq -c
```

The fix is to bound streams explicitly and keep the connection limit above that ceiling:

```nginx
http2_max_concurrent_streams 64;   # excess streams are QUEUED by the client, not refused
limit_conn mx_conn 256;            # now genuinely about parallel connections
```

`http2_max_concurrent_streams` is the half that does the real work, and it is polite: a client that
wants a hundred thumbnails simply sends the next request as each finishes. Nothing errors.

#### Before you believe any of this took effect

**A shared-memory zone's key cannot be changed by a reload.** Rename `mx_pages`'s key and the master
refuses the entire config:

```
[emerg] limit_req "mx_pages" uses the "$mx_pages_key" key while previously it used the "$binary_remote_addr" key
```

It then keeps the **old workers running the old config** — and it fails silently in both the places
you would check. `nginx -t` *passes*, because it tests in a fresh process with no prior zone to
disagree with. `systemctl reload nginx` *exits 0 and logs "Reloaded"*, because systemd only sees the
signal being delivered, not the master's rejection of it. Two edits and two reloads can go by with
nothing whatsoever changing.

So after any nginx change here, check the **workers**, not the file:

```bash
ps -o pid,lstart -C nginx     # every worker must be newer than your reload
grep -i emerg /var/log/nginx/error.log | tail
```

If a zone's key really must change, rename the zone (a new name has no previous key to contradict)
or `systemctl restart nginx`, which drops in-flight requests but clears the shared memory outright.

#### `limit_req`, and why it is three zones

The rate limit targets scanners walking paths at machine speed rather than anything a reader does.
It is **three zones**, not one, and the reason is structural rather than incidental:

**Everything this app answers is a PHP request.** A page, a cover thumbnail and the audio stream all
arrive at `location ~ \.php$` after `try_files`, so a single zone puts them in one bucket per
visitor. That looks fine until someone presses play on a large artist: the queue fills, the panel
renders a row per track, every visible row fetches its cover — and the burst is gone before the
**stream** is even requested.

(The split is not what fixes the HTTP/2 problem above — those refusals are `limit_conn`'s. It exists
because the shared bucket is a real latent problem in its own right: it costs nothing, and it is what
stops thumbnails from starving audio once the connection ceiling stops hiding the difference.)

So [`files/mixtape-limits.conf`](files/mixtape-limits.conf) sorts requests into three zones with a
`map` on `$request_uri`, and the vhost applies all three:

| Zone | What it holds | Limit |
| --- | --- | --- |
| `mx_dynamic` | pages, forms, everything else | 30r/s, burst 60, `nodelay` |
| `mx_cover` | song and album cover art | 30r/s, burst 200, `delay=60` |
| `mx_stream` | the audio stream | 10r/s, burst 20, `nodelay` |

Four things about that which are easy to get wrong:

- **`$request_uri`, not `$uri`.** The limits are applied *after* `try_files` has internally rewritten
  the request, so `$uri` is `/index.php` for every one of them. `$request_uri` keeps the original.
- **An empty key is not accounted.** That is nginx's documented way to exempt a request from a zone,
  and it is what keeps the three from counting against each other. The `mx_dynamic` map is written as
  the *inverse* of the other two, so nothing is ever counted twice.
- **Covers get `delay=`, not `nodelay`.** Past the first 60, requests are queued and released at
  30r/s rather than refused. A thumbnail that arrives 200ms late is invisible; a 429 is a permanently
  broken image, because `<img>` does not retry. (Covers are cached 30 days with an ETag, so this only
  bites on a first visit.)
- **A `map` regex containing `{36}` must be quoted.** nginx requires quoting for any value containing
  `{` or `}`; unquoted, it is a parse error rather than a rule that quietly never matches.

The stream's rate looks low and is not: one request starts a track, and a few more arrive per *seek*,
since a Range request past what the browser has buffered re-enters PHP before nginx takes over the
bytes.

## Scheduled library scan

The library scan (`php artisan app:update` — see
[`../artisan-commands.md`](../artisan-commands.md)) runs nightly on a **dedicated
systemd timer**, not Laravel's scheduler. A single scheduled command doesn't need
the scheduler's per-minute `schedule:run` indirection, and — decisively for a home
server that sleeps at night — a systemd timer with `Persistent=true` runs a
*missed* scan shortly after the next boot, whereas a skipped `dailyAt()` is simply
lost. It runs as **www-data** (same user as php-fpm) so it reads the app's `.env`,
reaches the DB, and writes `storage/logs` exactly as a request would.

**Before enabling, `app:update` must actually run on the box.** Confirm each, as
www-data, from the app root:

1. **getID3 is installed.** It's a normal (non-dev) dependency, so a prod
   `composer install --no-dev` includes it — but a box last deployed before it was
   added needs a fresh install.
2. **`.env` has the scanner block** (`MIXTAPE_MUSIC_PATH`, `MIXTAPE_AUDIOBOOKS_PATH`,
   `MIXTAPE_SCAN_ALERT_EMAIL` — see
   [`files/env.prod.template`](files/env.prod.template)). There are **no code
   defaults**: an unset path disables that area. After editing `.env`, re-cache:
   `php artisan config:cache` (a stale cached config is the classic "my new env var
   is ignored" trap).
3. **Migrations are applied** (`php artisan migrate --force`) — the scan needs the
   `tracks` / `collections` / taxonomy tables.
4. **www-data can read (and, for cleanup, write) the media** under
   `/var/media/{music,audiobooks}`.
5. **Run one scan by hand first** — `sudo -u www-data /usr/bin/php artisan app:update`
   — to seed the collection and surface any of the above interactively. The first
   run hashes the whole library (minutes); watch `storage/logs/library.log`.

Then install the units (as root):

| File | Destination | Purpose |
| --- | --- | --- |
| [`files/mixtape-library-scan.service`](files/mixtape-library-scan.service) | `/etc/systemd/system/…` | the oneshot unit (www-data, `TimeoutStartSec=1800`) |
| [`files/mixtape-library-scan.timer`](files/mixtape-library-scan.timer) | `/etc/systemd/system/…` | daily `05:30`, `Persistent=true` |

> **Keep this timer clear of the backup.** The scan's first act is to delete junk files inside
> `/var/media`, and restic exits 3 when a file disappears while it reads — a failed run, which fires
> the alert and leaves that night without a media snapshot. The backup starts at 04:00–04:15 and
> normally finishes in minutes; a large import of new records stretches it.

```bash
sudo install -m 0644 -o root -g root mixtape-library-scan.service mixtape-library-scan.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now mixtape-library-scan.timer
```

Verify: `systemctl list-timers mixtape-library-scan.timer` shows the next run;
`journalctl -u mixtape-library-scan.service` and `storage/logs/library.log` show
what happened. `app:update` alerts on its own (fatal / empty-area / withheld-deletions /
skipped-files → e-mail, and a non-zero exit for all but skipped files), so no `OnFailure=`
reporter is wired to the unit. The timer never passes `--allow-mass-delete`: a nightly scan that
finds a large part of an area gone keeps those rows and asks a person first
([`../artisan-commands.md`](../artisan-commands.md) → *Mass-delete guard*).

> **Adjust the cadence** in `mixtape-library-scan.timer` (`OnCalendar=`). Nightly
> suits a collection that changes occasionally; steady-state re-scans are
> near-instant, so a tighter cadence is cheap if you add media often.

## Scheduled ReplayGain

`app:replaygain` runs rsgain over the library, writing loudness tags into every folder not yet
measured; the player levels tracks by them once the nightly scan has read them in. Install rsgain
(`sudo apt install rsgain`) and **make the first run by hand** — it rewrites the whole collection, so
it comes after a verified restore and a trial on a scratch copy
([`commands.md` → *Measuring ReplayGain*](commands.md#measuring-replaygain)). Only then install the
units:

| File | Destination | Purpose |
| --- | --- | --- |
| [`files/mixtape-replaygain.service`](files/mixtape-replaygain.service) | `/etc/systemd/system/…` | the oneshot unit (www-data, no timeout, `OnFailure=` reporter) |
| [`files/mixtape-replaygain.timer`](files/mixtape-replaygain.timer) | `/etc/systemd/system/…` | Saturday `23:30`, deliberately **not** `Persistent` |

> **Saturday night, clear of the backup.** rsgain rewrites files in `/var/media`, and restic reading a
> file while it is rewritten stores whatever half it saw. A week's new folders take minutes, which
> leaves hours before the backup's 04:00; the 05:30 scan then reads the tags in. That is also why the
> timer is **not `Persistent`**: a catch-up run starts whenever the box boots, 03:55 included, and a
> missed week only means the new folders wait for the next Saturday.

> **No `TimeoutStartSec`, on purpose.** A tag that outgrows a file's padding is written by rewriting
> the whole file, and a unit killed part-way through leaves a truncated mp3.

```bash
sudo install -m 0644 -o root -g root mixtape-replaygain.service mixtape-replaygain.timer /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now mixtape-replaygain.timer
```

Verify: `systemctl list-timers mixtape-replaygain.timer` shows the next Saturday;
`journalctl -u mixtape-replaygain.service` and `storage/logs/library.log` show what was measured.

## Scheduled share-link prune

Share links expire after seven days, and a dead row is kept for a while after that
on purpose — the owner's list at `/dashboard/shared` shows it, so a link a friend
opens on day nine can be re-sent in one press rather than having vanished. What
sweeps them eventually is a **weekly** timer running Laravel's own prune command:

```
php artisan model:prune
```

**No `--model`, deliberately.** The command discovers every model using `Prunable` or
`MassPrunable`, and `Share` is the only one, so naming it buys nothing — while passing a
backslashed class name through a unit file costs a silent failure mode: `model:prune`
filters `--model` by `class_exists` alone, so a name mangled by systemd's own unescaping
prints "No prunable models found." and exits 0. That is a green weekly timer that prunes
nothing, forever.

The window is `App\Models\Share::PRUNE_AFTER_DAYS` (30) past `valid_until`, so the
command is idempotent and a missed week costs nothing — the next run deletes
exactly what this one would have. **Weekly rather than daily for that reason**: a
30-day window swept daily deletes the same set six more times for nothing.

A dedicated timer rather than Laravel's scheduler, for the reason spelled out
above the library scan: a home server asleep at the scheduled hour needs
`Persistent=true`, and a skipped `dailyAt()` is never caught up.

**Check it before enabling.** `--pretend` counts without deleting, which is the
honest way to find out that a fresh instance has nothing to sweep — or that a
long-running one has more than expected:

```bash
sudo -u www-data /usr/bin/php /var/www/mixtape.prod/artisan model:prune --pretend
```

| File | Destination | Purpose |
| --- | --- | --- |
| [`files/mixtape-share-prune.service`](files/mixtape-share-prune.service) | `/etc/systemd/system/…` | the oneshot unit (www-data) |
| [`files/mixtape-share-prune.timer`](files/mixtape-share-prune.timer) | `/etc/systemd/system/…` | Mondays `03:30`, `Persistent=true` |

```bash
sudo install -m 0644 -o root -g root mixtape-share-prune.service mixtape-share-prune.timer /etc/systemd/system/
sudo systemctl daemon-reload
```

**Check what systemd parsed, before running anything.** What the unit *file* says and what
PHP actually receives are two different questions whenever a command line holds escaping,
quoting or `%` specifiers. `systemctl cat` answers the first; only this answers the second:

```bash
systemctl show mixtape-share-prune.service -p ExecStart
```

```
ExecStart={ path=/usr/bin/php ; argv[]=/usr/bin/php /var/www/mixtape.prod/artisan model:prune ; … }
```

It is read-only and needs no run, which makes it the cheapest way to settle any unit's command
line — not just this one.

**Then run it once by hand** and read the journal, before arming the timer:

```bash
sudo systemctl start mixtape-share-prune.service
systemctl status mixtape-share-prune.service --no-pager
```

`Type=oneshot`, so `start` blocks until it finishes. What proves the install is
`status=0/SUCCESS` together with artisan's own line — `No prunable [App\Models\Share] records
found.` is a *success*: it means discovery found the model and the database answered, where
`No prunable models found.` would mean it found nothing to look at. A fresh instance
has nothing old enough to sweep for weeks, so zero is the expected count, and the run is still
worth making: it is the only check that the unit executes as **www-data under systemd**, whose
environment is not the one `sudo -u www-data` from your shell gives it.

```bash
sudo systemctl enable --now mixtape-share-prune.timer
```

> `enable --now` starts the **timer**, not the service — `LAST` stays `-` in `list-timers` until
> the first scheduled run. That is why the hand-run above is a separate step rather than
> something to leave to Monday.

Verify with `systemctl list-timers mixtape-share-prune.timer` and
`journalctl -u mixtape-share-prune.service`. There is no `OnFailure=` reporter: a
failure here leaves a few stale rows in one table, not a broken instance or a lost
backup, and the next week's run picks them up.

> **It cannot delete a live link.** The window is a column comparison against a
> fixed grace period and `Share` is the app's only prunable model, so the blast
> radius is one table and one `WHERE` clause. `PruneSharesTest` asserts both edges
> of that window and that a live link survives.

## Scheduled database backup

The media library is the only thing whose loss is permanent — but it is not the only
thing that cannot be rebuilt. The database splits cleanly in two:

- **Derived**, and free to lose: tracks, albums, artists, genres, authors, narrators.
  `app:update` reconstructs all of it from the files in well under a minute.
- **Not derived, and gone forever**: accounts and their 2FA enrolment, invites,
  playlists, listening history, player state, audiobook bookmarks, and **share links**.

The last of those is the sharpest. A share id *is* the capability, so a link already
sent to somebody cannot be reissued — restoring an account is an inconvenience, but
losing the `shares` table means links in other people's chat windows stop working and
there is no way to tell them.

A **daily** timer dumps the database to the backup drive, where the nightly restic run picks the
dumps up and takes them off-site ([`04`](04-going-public.md#step-8--backups-and-alerting)). The
job is a short root script, [`files/mixtape-db-backup`](files/mixtape-db-backup), around
`pg_dump`:

```
/mnt/usb/db-backups/mixtape-db-YYYY-MM-DD.dump
```

**Daily**, because a dump is megabytes and changes every time anyone plays a song.
Daily also sets the worst case for a restore: one day of listening history.

**It writes to the backup drive, not to `storage/`.** A dump that only exists on the
system disk is no use against the failure it is there for. The unit names the mount in
`RequiresMountsFor=` and the script refuses unless the drive is a mount point —
belt and braces, because the failure mode here is a *green light*: `mkdir -p` on an
unmounted path cheerfully creates the directory on the root filesystem, and the backup
then succeeds for months onto exactly the disk it was supposed to survive.

**The dump is verified, not just written.** `pg_dump --format=custom` writes to a
`.partial` name, `pg_restore --list` then reads its table of contents back, and only
then is it renamed into place. So a name in that directory means "this one restored",
not "this one finished writing", and a dump interrupted by a full disk or a pulled cable
is discarded rather than kept.

Retention is 30 days (`RETENTION_DAYS` at the top of the script), pruned by the date in the
filename rather than by mtime — a file copied or restored carries a new mtime, where
the name still carries the date of the data. The restic snapshots keep one dump a month
for a year beyond that.

| File | Destination | Purpose |
| --- | --- | --- |
| [`files/mixtape-db-backup`](files/mixtape-db-backup) | `/usr/local/sbin/mixtape-db-backup` (`750 root:root`) | the dump: `DATABASE`, `BACKUP_DIR` and `RETENTION_DAYS` at the top |
| [`files/mixtape-db-backup.service`](files/mixtape-db-backup.service) | `/etc/systemd/system/…` | the oneshot unit (root) |
| [`files/mixtape-db-backup.timer`](files/mixtape-db-backup.timer) | `/etc/systemd/system/…` | daily `02:30`, `Persistent=true` |

```bash
sudo systemctl enable --now mixtape-db-backup.timer
systemctl list-timers mixtape-db-backup.timer
```

**Check it by hand first**, which costs one dump:

```bash
sudo systemctl start mixtape-db-backup.service
journalctl -u mixtape-db-backup.service -n 20 --no-pager
sudo ls -lh /mnt/usb/db-backups
```

Unlike the library scan and the share prune, this one **does** have an `OnFailure=`
reporter, for the same reason the restic backup does: a failed scan leaves stale rows
and the next run fixes them, where a failed backup leaves nothing and you find out when
you need it. Its `OnFailure=notify-failure@%n.service` is the same template every job uses
([`04`](04-going-public.md#alerting)), started with this unit's name, so the push names the
database and marks that job's own dead-man's switch rather than the restic run's. Until
`04`'s alerting is installed, the template does not exist and a failure reports nothing.

**It runs as root**, unlike the library scan and the share prune — forced by the
drive, not chosen. The backup disk is exFAT, which carries no Unix permissions and is
therefore mounted with fixed ownership (`uid=1000,gid=1000,umask=077`; with `022`, every
account on the box, the web server's included, reads every dump), so `www-data` can
neither write to it nor read it.

**And so it runs no PHP.** `php artisan app:db-backup` does the same work, but run as root
it would execute whatever is in the app tree, and `www-data` writes part of that tree
(`storage/`, `bootstrap/cache/`): a compromised web worker would be root at the next 02:30.
The script runs `pg_dump` and `pg_restore` as `postgres`, over the local socket with peer
authentication, so it needs no password either, and nothing a web request can change runs
with root's rights. Its dumps have the names and format the command's have, so
`app:db-restore` reads them.

**It is a full dead-man's switch** if you set `HC_MIXTAPE_DB_BACKUP` in
`/etc/notify/secrets.env`: `OnFailure=` reports a run that ran and failed, while the
success ping (`notify --ok`) is what catches a timer that never fired at all. Give it a
check of its **own** — sharing the restic run's URL means a failed dump marks that
period red and sends you to the wrong job. Both are optional; unset, they skip.

### Restoring

```bash
d=$(sudo mktemp -d) && sudo cp -r /mnt/usb/db-backups/. "$d" && sudo chown -R www-data: "$d"
sudo -u www-data /usr/bin/php /var/www/mixtape.prod/artisan app:db-restore --path="$d"
sudo rm -r "$d"
```

`www-data` cannot read the backup drive, so it restores from a private copy, and `--path`
points the command at it. `MIXTAPE_DB_BACKUP_PATH` would not: a cached config ignores the
environment.

Interactive: it lists the dumps newest-first, verifies the one chosen **before**
anything is dropped, and then asks you to **type the database name** — not to answer
yes. The mistake worth guarding against is not doubt, it is restoring the right dump
into the wrong database, and a yes/no question never asks which.

`--force` skips the typed confirmation and is **refused outright when
`APP_ENV=production`**. It exists so a development box can be reset from a script; on
the live instance an unattended restore is precisely the thing that should not be
possible.

> **Put the site in maintenance first** ([`mt artisan down --prod`](commands.md#driving-both-sites--mt)). Not enforced — a
> restore is also how you recover an instance that is already down — but `pg_restore
> --clean` drops each object before recreating it, and it will fight open connections
> over the objects it is dropping.

Everything written since the chosen dump is gone when this finishes, share links
included. Run `app:update` afterwards if the media library has changed since, since the
derived half will describe files as they were.

## What is deliberately not here

- **No queue worker.** Nothing in the app implements `ShouldQueue` and mail is sent synchronously, so
  there is no queue for a worker to drain. A systemd unit for one belongs to whichever change
  introduces the first queued job.

## Next

[`04-going-public.md`](04-going-public.md) — domain, exposure, TLS, and mail.
