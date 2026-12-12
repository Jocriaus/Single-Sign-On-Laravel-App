# Running the SSO server in Docker

`compose.yaml` runs three containers:

| Service | Image | What it does |
|---------|-------|--------------|
| `sso` | built from `Dockerfile` | nginx in front of PHP-FPM 8.3, as the unprivileged `www-data` account (uid 33); port 8000 |
| `db` | `mariadb:11.4` | the SSO database, in the named volume `db-data` |
| `scheduler` | the image built for `sso` | `php artisan schedule:work`: the nightly `sso:cleanup` at 02:30, in place of a cron line |

PHP-FPM is used rather than Apache mod_php or `php artisan serve` because single-logout notices to apps are
then sent after the response (the person signing out does not wait for every app), and because it answers
many requests at once: an app that fetches this server's signing keys while handling a logout notice gets
them straight away.

The container serves plain HTTP, by default on `127.0.0.1:8000` of the Docker host. In production put a
TLS-terminating reverse proxy in front of it (see [Behind a proxy](#behind-a-proxy)).

## One settings file, and `--env-file` on every command

All settings are in `.env.docker`, which git ignores. **Every `docker compose` command for this stack is
run with `--env-file .env.docker`**, for example `docker compose --env-file .env.docker ps`. The `db`
service takes only `DB_DATABASE`, `DB_USERNAME` and `DB_PASSWORD` from that file, so it never receives
`APP_KEY` or the other SSO settings. The `sso` and `scheduler` containers get the whole file, which holds no
database root password: there is none to set. Write values without quotes and without `$`.

**Do not forget `--env-file`.** Without it, Compose reads a file named `.env` in the same directory instead,
and this repository has one: the settings for running the server without Docker. If the values the `db`
service needs are missing there, the command stops with an error that names the first missing variable
and ends with "run docker compose with --env-file .env.docker". But if that `.env` defines `DB_DATABASE`,
`DB_USERNAME` and a non-empty `DB_PASSWORD`, nothing is refused: on a first start the database would be
created with those development values while the SSO reads `.env.docker`. Always pass
`--env-file .env.docker`, for example through a shell alias or a small wrapper script of your own
(`alias dcsso='docker compose --env-file .env.docker'` in bash).

**Database root.** MariaDB gives `root` a random password on its first start. Nothing uses it, and `root`
exists only inside the `db` container (`root@localhost`; there is no `root@'%'`, so the `sso` container
cannot connect as root). The image prints that password once, in the `db` log of the first start
("GENERATED ROOT PASSWORD"); you never need it. Root work goes through the account `mysql@localhost`, which
signs in over the unix socket without a password, and only for the container's `mysql` system user:

```bash
docker compose --env-file .env.docker exec -u mysql db mariadb
```

## First start

1. Create the settings file:

   ```bash
   cp .env.docker.example .env.docker
   ```

2. Replace **every value that contains `CHANGE_ME`**. While one is left, the `sso` container stops with,
   for example, "APP_KEY in .env.docker is still the CHANGE_ME placeholder. Replace every CHANGE_ME value and
   start again." and the `db` container with "DB_PASSWORD in .env.docker is still the CHANGE_ME placeholder."
   (both keep restarting until you fix the file).
   - `APP_KEY`: build the image and create a key:

     ```bash
     docker compose --env-file .env.docker build
     docker compose --env-file .env.docker run --rm --no-deps sso php artisan key:generate --show
     ```

     Paste the `base64:...` value (base64: and 44 characters). Keep it: changing it signs everyone out.
   - `DB_PASSWORD`: a long random value, for example `php -r "echo bin2hex(random_bytes(24));"`.
   - `SSO_ISSUER` and `APP_URL`: the address people and apps use (see [The issuer](#the-issuer)).

3. Start:

   ```bash
   docker compose --env-file .env.docker up -d --build
   docker compose --env-file .env.docker ps        # sso becomes "healthy"; port 127.0.0.1:8000->8080
   curl http://localhost:8000/actuator/health      # {"status":"UP"}
   ```

   On every start the `sso` container checks the settings, waits for the database (up to 2 minutes, then it
   stops and prints the database's last error), runs `php artisan migrate --force --isolated` (on a new,
   empty database the first migration runs without `--isolated`, because the lock table does not exist
   yet), runs the seeder only when the `users` table is empty (the user types, the four roles and the
   `admin` account), runs `php artisan sso:install` (creates the signing key if there is none; it never
   overwrites one) and `php artisan optimize`, then starts nginx and PHP-FPM.

4. **The seeded `admin` account, with the published password `password123`, exists from the first start.**
   Sign in at `http://localhost:8000/login` as `admin` and choose a new password **before** the port is
   reachable by anyone else (before you point a proxy or a DNS name at it).

5. Run the production check until it prints "Production settings look safe.":

   ```bash
   docker compose --env-file .env.docker exec sso php artisan sso:check
   ```

   It exits with an error and lists every unsafe setting. On a local `http://localhost` test it always
   reports `SSO_ISSUER` (not `https://`, and `localhost`) and `SESSION_SECURE_COOKIE`; those go away only with
   a real HTTPS address.

6. Register apps at `/admin/apps`.

MariaDB reads its settings only on its very first start, when it creates the database in the `db-data`
volume. Two consequences:

- Changing `DB_PASSWORD` in `.env.docker` later does not change the database's password: the `sso`
  container then stops after 2 minutes with "Last error: ... Access denied for user ...". Change it in the
  database too, through the root shell (`ALTER USER 'sso'@'%' IDENTIFIED BY '...';`).
- **A `db-data` volume made by an earlier version of this stack keeps its old accounts**: a root account
  reachable over the network with the old root password, and no local socket account. The root-shell and
  dump commands in this guide (`exec -u mysql db ...`) fail there. If that volume holds nothing you need,
  remove the old stack before the first real start:

  ```bash
  docker compose --env-file .env.docker down -v
  ```

  This deletes the database **and the signing key** (both volumes). If the volume does hold data you need,
  keep it, and do not rely on the socket commands.

On a new installation that holds no data yet, the same `down -v` and a new start is also the simplest way
out of any wrong first-start value.

## Settings

All in `.env.docker` (run `up -d` again after a change; the container caches its config at start).

| Setting | Meaning |
|---------|---------|
| `APP_KEY` | Encrypts sessions and cookies. Required (`base64:` and 44 characters); keep it. |
| `APP_ENV`, `APP_DEBUG` | `production` and `false`. |
| `SSO_ISSUER` | This server's public address, written into every token. Apps must use exactly this value. |
| `APP_URL` | The same address. |
| `SSO_BIND` | Where port 8000 is published: `127.0.0.1` (default, this machine only) or `0.0.0.0` (see below). |
| `SSO_TRUSTED_PROXIES` | Addresses of the reverse proxy in front (comma separated). Empty when there is none. |
| `SESSION_SECURE_COOKIE` | `true` as soon as you serve HTTPS; `sso:check` fails while it is `false`. |
| `SSO_ADMIN_CLIENT_SECRET` | Empty, or 24+ random characters to create the API documentation client. |
| `SESSION_DRIVER`, `CACHE_STORE` | `database`: sessions, rate-limit counters and the migration lock live in MariaDB. |
| `LOG_CHANNEL` | `stderr`: logs go to `docker compose ... logs sso`, not to files. |
| `SSO_RATE_LIMIT_*` | Requests per minute per address (see the README). |
| `DB_*` | How the SSO reaches MariaDB (`DB_HOST=db`, the service name), and the database the `db` container creates. |
| `PASSPORT_PRIVATE_KEY`, `PASSPORT_PUBLIC_KEY` | Optional: the signing key as text instead of the key files (see below). |

The containers never see `.env` (the file for running the server without Docker; it is also kept out of the
image), and with `--env-file .env.docker` Compose does not read `.env` either.

## Where things live

| What | Where | Kept across `down` / `up` |
|------|-------|---------------------------|
| Signing key | `storage/oauth-private.key` and `oauth-public.key` in the volume `sso-storage` (mounted at `/var/www/html/storage`) | Yes |
| Accounts, apps, tokens, sessions, activity log | MariaDB, volume `db-data` | Yes |
| Application logs | the container's output: `docker compose --env-file .env.docker logs sso` | No |

The signing key is kept as files in a volume rather than in `.env.docker` so that `sso:install` can create
it on the first start without anyone handling the key, and so that it is never in the image or in a
settings file that gets copied around. If you prefer to manage it as a secret yourself, put the two PEM
texts in `PASSPORT_PRIVATE_KEY` and `PASSPORT_PUBLIC_KEY` (one line each, `\n` for the line breaks); the files
are then not used and `sso:install` leaves them alone.

`storage/` must be writable by uid 33 (`www-data`). A named volume gets that right by itself. On Kubernetes,
or with a bind mount in place of the volume, make the directory owned by uid 33 (for example
`fsGroup: 33`, or `chown -R 33:33` on the host directory).

**Do not run `docker compose down -v` on a stack in use**: `-v` deletes both volumes, that is the signing key
(every app's tokens stop verifying) and the database.

## Everyday commands

```bash
docker compose --env-file .env.docker exec sso php artisan sso:check
docker compose --env-file .env.docker exec sso php artisan tinker
docker compose --env-file .env.docker logs -f sso
docker compose --env-file .env.docker exec scheduler php artisan schedule:list
docker compose --env-file .env.docker exec -u mysql db mariadb      # root shell (unix socket, no password)
docker compose --env-file .env.docker pull db && docker compose --env-file .env.docker up -d --build
```

## Backups

Backups go to a directory **outside the repository**, so that a later `git add` can never pick them up.
The examples, run from the repository's directory, use `../sso-backup/` next to it; create it first
(`mkdir ../sso-backup`). Keep that directory, or wherever you move the files, private and off the web
server. (`.gitignore` also ignores `oauth-*.key` and `sso-backup*.sql` in the repository's top directory,
as a safety net only.)

**Signing key.** Copy the two files out once and keep the private key private (it signs every token; anyone
who has it can sign in to every app as anyone). It changes only if you replace it:

```bash
docker compose --env-file .env.docker cp sso:/var/www/html/storage/oauth-private.key ../sso-backup/
docker compose --env-file .env.docker cp sso:/var/www/html/storage/oauth-public.key ../sso-backup/
```

(`docker compose cp` copies the bytes as they are. Do not use `exec ... cat ... > file`: Windows PowerShell
rewrites such output as UTF-16 and the key is unusable.)

To put a saved key back (for example into a new `sso-storage` volume, after the stack has started and made
a new key), copy the files in, give them back to `www-data` with the same modes, and restart. The `chown`
and `chmod` are not optional: `docker compose cp` leaves the files owned by root and readable by everyone
(mode 0755).

```bash
docker compose --env-file .env.docker cp ../sso-backup/oauth-private.key sso:/var/www/html/storage/oauth-private.key
docker compose --env-file .env.docker cp ../sso-backup/oauth-public.key sso:/var/www/html/storage/oauth-public.key
docker compose --env-file .env.docker exec -u root sso chown www-data:www-data storage/oauth-private.key storage/oauth-public.key
docker compose --env-file .env.docker exec -u root sso chmod 600 storage/oauth-private.key
docker compose --env-file .env.docker exec -u root sso chmod 660 storage/oauth-public.key
docker compose --env-file .env.docker restart sso
curl http://localhost:8000/oauth2/jwks       # the "kid" is the one from before
```

**Database.** Dump inside the container, through the socket account, and copy the file out (same reason as
above):

```bash
docker compose --env-file .env.docker exec -u mysql db sh -c 'mariadb-dump --single-transaction "$MARIADB_DATABASE" > /tmp/sso-backup.sql'
docker compose --env-file .env.docker cp db:/tmp/sso-backup.sql ../sso-backup/
docker compose --env-file .env.docker exec -u mysql db rm /tmp/sso-backup.sql
```

The dump holds password hashes, tokens and personal details: store it as carefully as the key.

## The issuer

`SSO_ISSUER` must be one address that **browsers and every app server** can reach, because browsers are sent
to it to sign in and apps fetch the keys and exchange codes at the addresses the server publishes, all
derived from it.

- **App on the host, SSO in Docker** (local development): `SSO_ISSUER=http://localhost:8000` works. The
  browser and the app both reach the published port on `localhost`.
- **App also in a container:** inside a container `localhost` is the container itself, so the app cannot
  reach `http://localhost:8000`. It can reach the host at `http://host.docker.internal:8000`, but the server
  still publishes `http://localhost:8000/...` addresses and puts `iss: http://localhost:8000` in its tokens, so
  the app must still be configured with `SSO_ISSUER=http://localhost:8000` and would then fail to fetch
  them. Use a name that resolves to the SSO for both: in production the public DNS name behind the proxy; for
  local work, for example, put both containers on one Docker network and give the SSO a hostname that the
  browser's machine also resolves to it. On Windows `host.docker.internal` may resolve, outside Docker, to a
  stale address, so do not rely on it from the browser.
- **Single-logout addresses** are called by the SSO container: an app on the host registered as
  `http://localhost:8001/sso/backchannel-logout` is not reachable from inside it (`localhost` is the SSO
  container). Register `http://host.docker.internal:8001/sso/backchannel-logout` for such a local app; in
  production use the app's public address.

## Behind a proxy

- **HTTP only.** Put a TLS-terminating proxy (nginx, Caddy, a load balancer) in front, set
  `SSO_ISSUER`/`APP_URL` to its `https://` address and `SESSION_SECURE_COOKIE=true`. The proxy must pass the
  `Host` header through: the server builds its redirects from it.
- **`SSO_BIND`.** The default `127.0.0.1` publishes port 8000 on this machine only, which suits a proxy on
  the same machine. Set `SSO_BIND=0.0.0.0` only when the proxy runs on another host, and then firewall the
  port so that only the proxy can reach it.
- **`SSO_TRUSTED_PROXIES`.** List the proxy's addresses. Left empty behind a proxy, the server sees every
  visitor as the proxy: everyone shares one sign-in limit of 30 a minute (`SSO_RATE_LIMIT_LOGIN`) and the
  audit logs show only the proxy. `*` trusts any sender's `X-Forwarded-*` headers, so it is safe only when
  the container's port is reachable from the proxy alone.

## Limits

- **One `sso` container.** Running more than one is not supported by this setup as written. It would need the
  same signing key in every container (supplied through `PASSPORT_PRIVATE_KEY` / `PASSPORT_PUBLIC_KEY`, not a
  volume per container), sessions and cache in the shared database (already the case), and one container, or
  a separate deploy step, that runs the migrations and the first seed. `migrate --isolated` only stops two
  starts from migrating at the same moment once the database exists, not on its very first start.
- **Health is reported, not acted on.** If nginx or PHP-FPM inside the container dies, the healthcheck turns
  the container "unhealthy", but Docker restarts containers only when they exit, not on health alone.
  Monitor the health status (or `GET /actuator/health`) and restart the container when it is unhealthy.
- Logs are not written to files in the container; collect them from Docker. The access log records paths
  without query strings.
