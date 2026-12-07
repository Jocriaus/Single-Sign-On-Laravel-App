# Starter kits

What a BulSU app installs to sign in through this SSO server. Each kit replaces the app's login form with
"Sign in with BulSU" and handles single logout.

| Your stack | Use |
|------------|-----|
| Laravel 10, 11, 12 (with or without Sanctum) | [laravel/](laravel/README.md) |
| Express (Node 20.6+) | [express/](express/README.md) |
| React or Vue in front of either | [frontend.md](frontend.md) |

Follow the kit's own `README.md`. Every kit needs the same three things:

1. **Register the app** in this server's admin console. An ICTO admin opens `/admin/apps`, chooses
   **Register app** and enters the app's redirect address, its sign-out return address and its single-logout
   address (the kit's README gives all three). The console then shows the client id and the client secret.
   **The secret is shown only once**; keep it in the app's environment, never in git.
2. **Set `SSO_ISSUER`** to this server's address: `http://localhost:8000` in development (the kits' default),
   the public `https://` address in production. It must match the server's `SSO_ISSUER` exactly, because it is
   written into every token and the kit checks it.
3. **Set the client id and secret** from step 1 in the app's `.env`.

Both kits use the authorization code flow with PKCE and start sign-in with a GET redirect. PKCE is required by
this server for every app unless an ICTO admin switches **Require PKCE** off for it, so leave it on.

## What the app receives

The ID token carries these claims:

| Claim | Meaning |
|-------|---------|
| `sub` | The SSO user id, as a string. Never changes; store this. |
| `preferred_username` | The sign-in name (student or employee number). An SSO admin can change it. |
| `name`, `given_name`, `family_name`, `middle_name` | The person's name; the three parts are left out when empty |
| `email` | |
| `roles` | `ICTO_ADMIN`, `ADMIN`, `STUDENT`, `EMPLOYEE`, and any further role an ICTO admin created |
| `user_type` | `Admin`, `Employee` or `Student` |
| `updated_at` | When the account last changed, in unix seconds |
| `sid` | The SSO session, used by single logout |

The kits ask for the scopes `openid profile email`. Who may sign in to an app is decided on the SSO server by
the app's "who can sign in" rule; people who fail it see "You don't have access" there and never reach the app.

## Checked end to end

On 2026-11-22 both kits ran against this server (the Express kit on port 3000, the Laravel kit installed in a
fresh Laravel 12 app on port 8001), using the kits' earlier copies, kept in the repository of the server this one replaces:
sign-in with the password, sign-in to the second app without it, single logout across both apps while the same
person in another browser stayed signed in, and the "You don't have access" page for an app limited to
`EMPLOYEE`.

On 2026-12-07 the copies in this repository were installed in scratch projects by following their own
READMEs, without setting `SSO_ISSUER` (the default `http://localhost:8000` was used), and run against this
server: the Express kit signed a student in with the SSO password and showed that student's id, sign-in name,
name, email and roles; the Laravel kit, installed in a fresh Laravel 12 app, then signed the same person in
with no password prompt; signing out through the Laravel kit ended that session, and the next sign-in asked
for the SSO password again. The Express kit's own page shows only the fields it keeps in the session; the ID
token itself carried `given_name`, `family_name` and `updated_at` as well. Not re-run this time: the second
browser staying signed in, the "You don't have access" page, and a second logout after the Express kit had
fetched the signing keys.

One thing to know when trying this on Windows with `php artisan serve`, which handles one request at a time:
the Express kit fetches this server's signing keys only when its first logout notice arrives, and that fetch
waits behind the notice itself, so the first notice times out (this server logs a warning) and that app stays
signed in. While the kit has the keys, notices work; it keeps them for 10 minutes and then fetches them again
at the next notice, with the same result. The Laravel kit fetches the keys at sign-in and keeps them for an
hour, so it is not affected in the same way. Production servers handle requests in parallel and are not
affected at all.
