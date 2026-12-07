# BulSU SSO for Express

`sso.js` adds "Sign in with BulSU" to an Express app, with single logout. Your server keeps the tokens; the
browser only gets your app's session cookie. `server.js` is a small example app that uses it.

## Try it

1. Run the SSO server (see the main `README.md` of this repository). Locally it is at `http://localhost:8000`.
2. Register the app. Sign in to the SSO as an ICTO admin, open `/admin/apps`, choose **Register app** and enter:
   - Redirect URI: `http://localhost:3000/auth/callback`
   - Sign-out return address: `http://localhost:3000/`
   - Single-logout address: `http://localhost:3000/auth/backchannel-logout`

   Leave **Require PKCE** on (the kit uses it). The console shows the client id and the client secret; the
   secret is shown only once.
3. `cp .env.example .env` and fill in the client id, client secret and a random `SESSION_SECRET`.
   `SSO_ISSUER` is already `http://localhost:8000`.
4. `npm install`, then `npm start` (Node 20.6 or newer), and open `http://localhost:3000`.

## Use it in your app

Copy `sso.js` and add its dependencies (`npm install openid-client jose express-session`). Then:

```js
import session from 'express-session';
import { createSso } from './sso.js';

app.use(session({ /* your session settings; cookie sameSite must be 'lax' */ }));

const sso = await createSso({
  issuer: process.env.SSO_ISSUER,
  clientId: process.env.SSO_CLIENT_ID,
  clientSecret: process.env.SSO_CLIENT_SECRET,
  appUrl: process.env.APP_URL,
  // Optional: look the user up in your own database.
  toUser: async (claims) => db.users.findBySsoId(claims.sub),
});
app.use(sso.router);

app.get('/api/grades', sso.requireLogin, (req, res) => { /* req.session.user */ });
```

| Route | Who calls it |
|-------|--------------|
| `GET /auth/login` | Browser. Add `?returnTo=/some/page` to come back to a page. |
| `GET /auth/callback` | Browser, sent back by the SSO server |
| `GET /auth/logout` | Browser. Ends this app's session and the SSO session. |
| `GET /auth/me` | Your frontend: the signed-in user as JSON, or 401 |
| `POST /auth/backchannel-logout` | The SSO server |

`requireLogin` answers 401 JSON for `/api/...` routes and redirects pages to the SSO login.

`toUser` decides what goes in `req.session.user`. Return `null` to refuse someone (403). By default it keeps the
SSO claims: `id` (the SSO user id, `sub`, which never changes), `username`, `name`, `email`, `roles` and
`userType`. The ID token also carries `given_name`, `family_name`, `middle_name` (left out when empty) and
`updated_at`; `toUser` receives all of them in `claims`.

Which people may sign in is decided on the SSO server, by the "who can sign in" rule chosen when the app was
registered. Others see "You don't have access" there and never reach your app.

## Single logout

When the user signs out of the SSO, from your app or any other, the SSO server POSTs a signed `logout_token`
to `/auth/backchannel-logout`. The kit verifies it, remembers that SSO session as signed out, and ends the
matching session in your app on its next request.

The default memory store only works when the app runs as one process. With several (PM2 cluster mode, several
servers) pass `signedOutSessions` backed by a shared store, for example Redis:

```js
signedOutSessions: {
  add: (sid) => redis.set(`sso:signed-out:${sid}`, '1', { EX: 86400 }),
  has: async (sid) => (await redis.exists(`sso:signed-out:${sid}`)) === 1,
},
```

## Production checklist

- `APP_URL` and all three registered addresses use `https://`. Behind a proxy that terminates HTTPS, set
  `app.set('trust proxy', 1)`.
- Use a real session store (for example `connect-redis`), not the default MemoryStore.
- `SSO_ISSUER` is the public `https://` address of the SSO server, and the app is registered again there:
  client ids and secrets belong to one SSO server.
- `SSO_CLIENT_SECRET` and `SESSION_SECRET` live in the environment, never in git.
