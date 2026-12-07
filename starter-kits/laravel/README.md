# BulSU SSO for Laravel (10, 11, 12)

Replaces your app's login form with "Sign in with BulSU". After sign-in the user is logged in with Laravel's
normal session, so `auth` middleware, policies, `Auth::user()` and Sanctum SPA authentication keep working.
Signing out of any BulSU app signs the user out of yours too.

## What's in the kit

| File | What it does |
|------|--------------|
| `config/sso.php` | Settings, read from `.env` |
| `app/Sso/SsoServiceProvider.php` | Registers the routes and the single-logout check |
| `app/Sso/SsoController.php` | Sign-in, sign-out, single logout, and `findUser()` which you adjust |
| `app/Sso/SsoClient.php` | Talks to the SSO server and verifies its tokens |
| `app/Sso/EndSignedOutSsoSession.php` | Logs a user out here after they signed out of the SSO |
| `database/migrations/..._add_sso_sub_to_users_table.php` | Adds `users.sso_sub`, the stable SSO user id |

Routes it adds:

| Route | Who calls it |
|-------|--------------|
| `GET /sso/login` | Browser. Add `?return_to=/some/page` to come back to a page. |
| `GET /sso/callback` | Browser, sent back by the SSO server |
| `GET /sso/logout` | Browser. Ends this app's session and the SSO session. |
| `POST /sso/backchannel-logout` | The SSO server (no session, no CSRF token) |

## Install

1. Copy `config/`, `app/Sso/` and `database/migrations/` into your project.
2. Install the JWT library:

   ```bash
   composer require firebase/php-jwt
   ```

3. Register the provider:
   - Laravel 11 and 12: add `App\Sso\SsoServiceProvider::class` to `bootstrap/providers.php`.
   - Laravel 10: add it to the `providers` array in `config/app.php`.
4. Run the migration: `php artisan migrate`.
5. Send guests to the SSO instead of your login form:
   - Laravel 11 and 12, in `bootstrap/app.php`:

     ```php
     ->withMiddleware(function (Middleware $middleware) {
         $middleware->redirectGuestsTo('/sso/login');
     })
     ```

   - Laravel 10, in `app/Http/Middleware/Authenticate.php`: return `route('sso.login')` from `redirectTo()`.

   Remove your old login and registration routes, or keep them only for local development.
6. Register your app in the SSO admin console. An ICTO admin (or you, if you are one) opens `/admin/apps` on
   the SSO server, chooses **Register app** and enters:
   - Redirect URI: `https://your-app/sso/callback`
   - Sign-out return address: `https://your-app/`
   - Single-logout address: `https://your-app/sso/backchannel-logout`

   Leave **Require PKCE** on (the kit uses it) and choose who can sign in: everyone with an active account, or
   only people with certain roles. The console then shows the client id and the client secret. The secret is
   shown only once, so copy it now.
7. Add to `.env`:

   ```dotenv
   SSO_ISSUER=https://sso.bulsu.edu.ph
   SSO_CLIENT_ID=...
   SSO_CLIENT_SECRET=...
   ```

   `SSO_ISSUER` is the SSO server's address exactly as the server reports it. If you leave it out, the kit
   uses `http://localhost:8000`, the address of the SSO server run with `php artisan serve` on your own
   machine. If your app runs on the same machine, give it another port, for example
   `php artisan serve --port=8001`, and use that address in step 6.

## Matching SSO users to your users

`SsoController::findUser()` decides who gets in. The default:

1. A user whose `sso_sub` equals the SSO user id signs in.
2. Otherwise a user with the same email who isn't linked yet gets linked (`sso_sub` is saved) and signs in.
3. Otherwise nobody signs in (403), unless `SSO_CREATE_USERS=true`, which creates the user.

Which people may reach your app at all is decided on the SSO server, by the "who can sign in" rule you chose
when registering it. People who fail the rule see "You don't have access" there and never reach your app.

Edit it if your users table is different, for example matching on a student number. The claims you get:

| Claim | Example | Notes |
|-------|---------|-------|
| `sub` | `"1042"` | SSO user id. Never changes. Store this. |
| `preferred_username` | `"2021-12345"` | Can be renamed by an SSO admin |
| `name` | `"Juan Dela Cruz"` | |
| `given_name`, `family_name`, `middle_name` | `"Juan"`, `"Dela Cruz"`, `"Santos"` | Left out when empty |
| `email` | `"juan.delacruz@bulsu.edu.ph"` | |
| `roles` | `["STUDENT"]` | SSO-wide roles: `ICTO_ADMIN`, `ADMIN`, `STUDENT`, `EMPLOYEE`, and any role an ICTO admin added |
| `user_type` | `"Student"` | Admin, Employee or Student |
| `updated_at` | `1767225600` | When the SSO account last changed, in unix seconds |

## React or Vue frontend

Keep your Sanctum SPA setup. The frontend sends the user to `/sso/login` with a full page change
(`window.location.href`), and after that its API calls are authenticated by the Laravel session as before.
See [../frontend.md](../frontend.md).

## Single logout

When the user signs out of the SSO, from your app or any other, the SSO server POSTs a signed `logout_token`
to `/sso/backchannel-logout`. The kit records the SSO session as signed out in your cache, and
`EndSignedOutSsoSession` logs the user out on their next request, as soon as Laravel loads them from the
session (before `auth` middleware, policies or Sanctum see them).

Use a cache store that every app server shares (`database`, the Laravel 11+ default, or `redis`). With
`file` or `array`, only the server that received the notice knows about it.

## Production checklist

- `APP_URL` and all three registered addresses use `https://`.
- `SSO_CLIENT_SECRET` lives only in `.env` or your secret store, never in git.
- `SESSION_SECURE_COOKIE=true`. Keep `SESSION_SAME_SITE=lax`: the session cookie must be sent when the
  SSO server redirects back.
- Register the app again on the production SSO server: client ids and secrets belong to one SSO server and
  do not work on another.
- The app server can reach the SSO server over HTTPS (it fetches the server's keys and exchanges codes).
