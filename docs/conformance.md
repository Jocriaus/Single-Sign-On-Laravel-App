# OpenID conformance

This page records a run of the OpenID Foundation's conformance suite against this server, and says how to
repeat it. **It was a local run on a developer's machine, not a certification.** Nothing here has been
submitted to or published by the OpenID Foundation.

## What the suite is

The OpenID Foundation publishes an open-source test harness, the
[conformance suite](https://gitlab.com/openid/conformance-suite). It plays the part of an app (a "relying
party"): it sends sign-in requests to the server under test, reads the codes, tokens and user information that
come back, and checks each answer against the OpenID Connect and OAuth 2.0 specifications. A set of tests is
called a *plan*; each test in a plan is a *module*. A module ends with one of these results:

| Result | Meaning |
|--------|---------|
| PASSED | Every check passed. |
| WARNING | It worked, but the server did something the specifications only recommend against, or left out something optional. Allowed in a certification. |
| REVIEW | It worked, and a person has to look at an uploaded screenshot (for example, of an error page). Allowed in a certification; the Foundation reviews the screenshots. |
| SKIPPED | The server's discovery document or answer says it does not support the feature tested. Allowed in a certification. |
| FAILED | The server did something the specifications forbid, or did not do something they require. |

The suite runs in Docker. Certification uses the Foundation's hosted copy at `www.certification.openid.net`
instead (see [the plans still to run](#plans-still-to-run-they-need-https)).

## The result

- **Date:** 2026-12-12.
- **Suite:** version 5.3.5 (tag `release-v5.3.5`, revision `dd82c6d`, as reported by `/api/server`), run
  locally in Docker from `docker-compose-prebuilt.yml`.
- **Plan:** `oidcc-basic-certification-test-plan` (the Basic OP profile), with server metadata `discovery` and
  client registration `static_client`. Configuration: [`conformance/basic-config.json`](conformance/basic-config.json).
- **Server:** this repository at commit `87bafba` on branch `feature/laravel-sso-server`, under
  `php artisan serve` with the issuer `http://host.docker.internal:8000`, MariaDB 10.4.
- **Outcome:** of the 35 modules in the plan, **21 PASSED, 6 WARNING, 4 REVIEW, 4 SKIPPED, 0 FAILED**. The
  four REVIEW results have their screenshots uploaded but have not been reviewed by a person, so they are not
  passes. No change to the server was needed. Three further modules of the Basic profile exist only for servers that offer
  dynamic client registration, which this server does not; the suite leaves them out of a `static_client` plan,
  so they were not run.

| # | Module | Result | Why, if not PASSED |
|---|--------|--------|--------------------|
| 1 | `oidcc-server` | WARNING | The ID token carries `roles` and `user_type` although only `openid` was asked for (accepted, see below). |
| 2 | `oidcc-response-type-missing` | PASSED | The server sent the browser back to the app with an `invalid_request` error. |
| 3 | `oidcc-idtoken-signature` | NOT RUN | Only in the `dynamic_client` variant of the plan; this server has no dynamic registration. |
| 4 | `oidcc-idtoken-unsigned` | NOT RUN | Only in the `dynamic_client` variant (it registers a client asking for unsigned ID tokens). |
| 5 | `oidcc-userinfo-get` | PASSED | |
| 6 | `oidcc-userinfo-post-header` | PASSED | |
| 7 | `oidcc-userinfo-post-body` | PASSED | |
| 8 | `oidcc-ensure-request-without-nonce-succeeds-for-code-flow` | PASSED | |
| 9 | `oidcc-scope-profile` | WARNING | User info has no `nickname`, `profile`, `picture`, `website`, `gender`, `birthdate`, `zoneinfo` or `locale`; the university does not hold them. |
| 10 | `oidcc-scope-email` | WARNING | `email` is also in the ID token, and `email_verified` is not returned (accepted, see below). |
| 11 | `oidcc-scope-address` | SKIPPED | The `address` scope is not offered (`scopes_supported` in discovery). |
| 12 | `oidcc-scope-phone` | SKIPPED | The `phone` scope is not offered. |
| 13 | `oidcc-scope-all` | SKIPPED | Needs the `address` and `phone` scopes. |
| 14 | `oidcc-alternate-happy-flow` | WARNING | Asks for `email openid`: the same two warnings as `oidcc-scope-email`. |
| 15 | `oidcc-display-page` | PASSED | |
| 16 | `oidcc-display-popup` | PASSED | |
| 17 | `oidcc-prompt-login` | REVIEW | Screenshot uploaded: the sign-in page shown again for `prompt=login`. |
| 18 | `oidcc-prompt-none-not-logged-in` | PASSED | The server answered `login_required`. |
| 19 | `oidcc-prompt-none-logged-in` | PASSED | |
| 20 | `oidcc-max-age-1` | REVIEW | Screenshot uploaded: the sign-in page shown again for `max_age=1`. |
| 21 | `oidcc-max-age-10000` | PASSED | |
| 22 | `oidcc-ensure-request-with-unknown-parameter-succeeds` | PASSED | |
| 23 | `oidcc-id-token-hint` | PASSED | |
| 24 | `oidcc-login-hint` | PASSED | |
| 25 | `oidcc-ui-locales` | PASSED | |
| 26 | `oidcc-claims-locales` | PASSED | |
| 27 | `oidcc-ensure-request-with-acr-values-succeeds` | WARNING | No `acr` claim in the ID token (accepted, see below). |
| 28 | `oidcc-codereuse` | PASSED | The second use of the code was refused with `invalid_grant`. |
| 29 | `oidcc-codereuse-30seconds` | PASSED | Also refused after 30 seconds, and the first access token stopped working. |
| 30 | `oidcc-ensure-registered-redirect-uri` | REVIEW | Screenshot uploaded: the SSO's own error page (HTTP 400), shown instead of going to the unregistered address. |
| 31 | `oidcc-ensure-post-request-succeeds` | PASSED | See the note on POST below. |
| 32 | `oidcc-server-client-secret-post` | PASSED | |
| 33 | `oidcc-request-uri-unsigned-supported-correctly-or-rejected-as-unsupported` | NOT RUN | Only in the `dynamic_client` variant (it registers `request_uris`). |
| 34 | `oidcc-unsigned-request-object-supported-correctly-or-rejected-as-unsupported` | SKIPPED | The server answered `request_not_supported`, which the module accepts as "request objects not supported". |
| 35 | `oidcc-claims-essential` | WARNING | No `name` in user info: the `claims` request parameter is not supported (`claims_parameter_supported: false`) and only `openid` was asked for. |
| 36 | `oidcc-ensure-request-object-with-redirect-uri` | REVIEW | Screenshot uploaded: the SSO's error page, because the request's `redirect_uri` is not registered; the module allows this outcome. |
| 37 | `oidcc-refresh-token` | PASSED | Uses the second app to check that one app cannot use another's refresh token. |
| 38 | `oidcc-ensure-request-with-valid-pkce-succeeds` | PASSED | |

Modules 3, 4 and 33 are the three not in the plan; the numbering follows the suite's full list of the Basic
profile.

### Accepted warnings

A WARNING does not stop a certification. Each one below is a deliberate choice, and changing it would break
what the apps rely on or claim something the server does not know.

- **`roles` and `user_type` in every ID token** (`oidcc-server`). They are BulSU's own claims; apps decide who
  may do what from them, as they did with the Spring Boot server. They are listed in `claims_supported`.
- **`email` in the ID token when the `email` scope is granted** (`oidcc-scope-email`,
  `oidcc-alternate-happy-flow`). The specification expects it only from user info. Apps read it from the ID
  token, as they did with the Spring Boot server; it is not added unless the app was granted `email`.
- **No `email_verified`** (same two modules). Accounts are created by administrators and the server never
  verifies an address, so it cannot truthfully say either `true` or `false`.
- **Missing profile claims** (`oidcc-scope-profile`). The university does not hold a nickname, picture,
  website, gender, birth date, time zone or locale for anyone. The server returns the names it has (`name`,
  `given_name`, `middle_name`, `family_name`), `preferred_username` and `updated_at`.
- **No `acr` claim** (`oidcc-ensure-request-with-acr-values-succeeds`). There is one way to sign in (a
  password), so there is no level to report; discovery does not advertise `acr_values_supported`.
- **No `claims` request parameter** (`oidcc-claims-essential`). Discovery says `claims_parameter_supported:
  false`; the specification makes it optional.

### Notes on the run

- **The browser.** Every module was driven by a script acting as the person at the browser: Playwright's
  Chromium (headless) opened each address the suite asked for, signed in through the real sign-in form as the
  test account, and returned to the suite. The four screenshots were taken by that browser and uploaded to the
  suite. Modules that expect no SSO session (`oidcc-prompt-none-not-logged-in`, `oidcc-display-page`,
  `oidcc-display-popup`, `oidcc-login-hint`, `oidcc-ui-locales`) started from an empty browser profile; the
  others shared one profile and so one SSO session.
- **POST to the authorization endpoint** (`oidcc-ensure-post-request-succeeds`). In a real browser the form
  POST comes from another site, so the browser does not send the SSO's session cookie (`SameSite=Lax`). The
  server therefore showed the sign-in page even though the person was already signed in there, and after
  signing in the code was issued as normal. The README already tells apps to use GET.
- **Attempts before the recorded plan.** The same 35 modules were first run with a plain HTTP client as the
  browser; the results were the same (the screenshot modules were then repeated with the real browser). One
  attempt with the real browser was abandoned because the driving script mangled `%` in addresses on Windows,
  which made the server answer `invalid_scope` for `openid%20profile`; the server was not at fault, and the
  recorded plan was run after fixing the script. In the recorded plan `oidcc-ensure-post-request-succeeds` ran
  twice: the first attempt never sent its request (another fault in the script) and was interrupted.

## How to repeat the run on this machine

Everything below was done on Windows 10 with Docker Desktop, XAMPP's PHP and MariaDB, and this repository.

### 1. Start the suite

Add this line to `C:\Windows\System32\drivers\etc\hosts` (Notepad run as administrator). The suite's address
must be this name; its certificate and callbacks use it.

```
127.0.0.1 localhost.emobix.co.uk
```

In a folder outside this repository:

```bash
curl -O https://gitlab.com/openid/conformance-suite/-/raw/master/docker-compose-prebuilt.yml
docker compose -f docker-compose-prebuilt.yml up -d
```

The first start downloads the images and takes a few minutes. Wait until
`curl -k https://localhost.emobix.co.uk:8443/api/server` answers with the suite's version (nginx answers 502
while the Java server is still starting). The suite's pages are at `https://localhost.emobix.co.uk:8443/`; the
certificate is self-signed, so the browser warns once.

### 2. Start this server where both the browser and the suite can reach it

The suite calls this server from inside its container (discovery, signing keys, token and user information),
and your browser calls it from Windows (sign-in pages). Both must use one address, because the issuer written
into every token must match the discovery address exactly. Docker Desktop gives containers the name
`host.docker.internal` for the Windows machine, and writes the same name into the Windows `hosts` file.

1. In `.env`, set (and note the old values to put back afterwards):

   ```
   SSO_ISSUER=http://host.docker.internal:8000
   APP_URL=http://host.docker.internal:8000
   ```

   Keep `SESSION_SECURE_COOKIE=false`: the run uses plain HTTP.
2. `php artisan config:clear`, then `php artisan serve --host=0.0.0.0 --port=8000`.
3. Check both sides:
   - From Windows: `curl http://host.docker.internal:8000/.well-known/openid-configuration`
   - From the suite's container, in the suite's folder:
     `docker compose -f docker-compose-prebuilt.yml exec server curl -s http://host.docker.internal:8000/.well-known/openid-configuration`

   Inside the container the name always worked (it resolves to Docker's own address, `192.168.65.254`). On
   Windows it did **not** work on 2026-12-12: Docker Desktop's line in `hosts` still held `192.168.252.112`, an
   address this machine no longer had, so requests hung. If that happens to you, change Docker Desktop's
   `host.docker.internal` line in `hosts` to `127.0.0.1` (as administrator), or restart Docker Desktop so it
   rewrites the line. For the recorded run the browser was told to resolve `host.docker.internal` to
   `127.0.0.1` instead (Chromium's `--host-resolver-rules`), which has the same effect without editing `hosts`.

`php artisan serve` on Windows answers one request at a time. That is enough here: the suite calls the server
only while no browser request is waiting.

### 3. Register two apps and a test account

Sign in to `/admin/apps` as an ICTO admin and register two apps, each with:

- Redirect address: `https://localhost.emobix.co.uk:8443/test/a/bulsu-sso/callback` (the part `bulsu-sso` is
  the plan's `alias`; if you change the alias, change the address)
- Scopes: `openid profile email`
- **Require PKCE: off.** The suite's tests send PKCE only in the one module that tests it. Switch it off only
  for these test apps, and remove them afterwards.

Note each app's client id and secret (the secret is shown once). The second app is used by the refresh-token
module, which checks that one app cannot use another's refresh token. Both apps accept both ways of sending the
secret, so the first app also serves as the suite's `client_secret_post` client.

Then create a test account in `/admin/users`: a student with a first, middle and last name and an email
address, whose password has already been changed (sign in once at `/login` and change it, or create it from
`php artisan tinker` with `must_change_password` false). The recorded run used sign-in number `2026-990001`.

### 4. Create the plan

At `https://localhost.emobix.co.uk:8443/`, choose **Create a new test plan**:

- Test plan: *OpenID Connect Core: Basic Certification Profile Authorization server test*
  (`oidcc-basic-certification-test-plan`)
- Server metadata location: `discovery`
- Client registration type: `static_client`
- Configuration: paste [`conformance/basic-config.json`](conformance/basic-config.json) and replace each
  `REPLACE_ME` with the client ids and secrets from step 3 (`client` and `client_secret_post`: the first app;
  `client2`: the second). `server.login_hint` is the test account's sign-in number.

The same can be done with the suite's API (no sign-in is needed in the local `dev` profile):

```bash
curl -k -X POST -H 'Content-Type: application/json' --data-binary @config.json \
  'https://localhost.emobix.co.uk:8443/api/plan?planName=oidcc-basic-certification-test-plan&variant=%7B%22server_metadata%22%3A%22discovery%22%2C%22client_registration%22%3A%22static_client%22%7D'
```

### 5. Run the modules

Open the plan and run each module in turn. When a module says it is waiting for the browser, follow its link,
sign in as the test account if the sign-in page appears, and let the browser return to the suite. Things to
know:

- **One module at a time.** Starting a module interrupts any module of the same plan alias that is still
  waiting. `oidcc-codereuse-30seconds` waits 30 seconds on purpose; let it finish.
- **Cookies matter.** `oidcc-prompt-none-not-logged-in`, `oidcc-display-page`, `oidcc-display-popup`,
  `oidcc-login-hint` and `oidcc-ui-locales` expect no SSO session: sign out of the SSO, or use a private
  window, first. `oidcc-prompt-none-logged-in`, `oidcc-max-age-10000` and `oidcc-id-token-hint` expect the
  session from their own first sign-in.
- **Screenshots.** Four modules ask for a screenshot to be uploaded on the module's page: the SSO's error page
  for an unregistered return address (`oidcc-ensure-registered-redirect-uri`,
  `oidcc-ensure-request-object-with-redirect-uri`) and the sign-in page shown the second time
  (`oidcc-prompt-login`, `oidcc-max-age-1`). They end as REVIEW.

The recorded run was driven by a script (kept outside the repository): it started each module through the
suite's API (`POST /api/runner`), polled `GET /api/runner/<id>` for the addresses the browser must open, opened
them in Playwright's Chromium (headless), signed in through the real sign-in form, took the screenshots with
that browser and uploaded them (`POST /api/log/<id>/images/<placeholder>`), and read each module's log
(`GET /api/log/<id>`).

### 6. Put things back

1. Stop `php artisan serve`.
2. Set `SSO_ISSUER` and `APP_URL` in `.env` back to their old values (normally `http://localhost:8000`) and run
   `php artisan config:clear`.
3. Remove the two test apps in `/admin/apps` and disable or remove the test account.
4. In the suite's folder: `docker compose -f docker-compose-prebuilt.yml down` (the images and the suite's
   `mongo/data` folder stay for next time).
5. `php artisan test`.

The `hosts` line for `localhost.emobix.co.uk` can stay.

## Plans still to run (they need HTTPS)

Three more plans are part of a full OpenID Provider certification. They need the server at a public `https://`
address, so they wait until the server is deployed. Run them on the Foundation's hosted suite at
`https://www.certification.openid.net/` (it asks you to sign in first), with the deployed
issuer's discovery address and `static_client`. For each, register test apps the same way as in step 3, with the
redirect address `https://www.certification.openid.net/test/a/<alias>/callback`, where `<alias>` is the alias in
that plan's configuration.

| Plan | What it checks | What to register in addition |
|------|----------------|------------------------------|
| `oidcc-config-certification-test-plan` | The discovery document and signing keys | Nothing more |
| `oidcc-rp-initiated-logout-certification-test-plan` | Sign-out started by an app (`/connect/logout`) | Post-logout address `https://www.certification.openid.net/test/a/<alias>/post_logout_redirect` |
| `oidcc-backchannel-rp-initiated-logout-certification-test-plan` | Sign-out notices sent to apps | Single-logout (back-channel) address `https://www.certification.openid.net/test/a/<alias>/backchannel_logout` and the post-logout address above |

Running the Basic plan again on the hosted suite, against the deployed server, is also needed: a
certification is granted only for results produced and published from `www.certification.openid.net`, never
for a local run like this one. The certification fee is USD 700 for OpenID Foundation members and USD 3,500 for
non-members; whether to certify is the owner's decision.
