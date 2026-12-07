// Example Express app using sso.js. Run it to try the SSO, or copy the parts you need into your own app.
import express from 'express';
import session from 'express-session';
import { createSso } from './sso.js';

const { SSO_ISSUER, SSO_CLIENT_ID, SSO_CLIENT_SECRET, APP_URL = 'http://localhost:3000', SESSION_SECRET } = process.env;
if (!SSO_ISSUER || !SSO_CLIENT_ID || !SSO_CLIENT_SECRET || !SESSION_SECRET) {
  console.error('Set SSO_ISSUER, SSO_CLIENT_ID, SSO_CLIENT_SECRET and SESSION_SECRET in .env (see .env.example).');
  process.exit(1);
}

const app = express();
// Behind a reverse proxy (nginx, IIS) that terminates HTTPS, uncomment so secure cookies work:
// app.set('trust proxy', 1);

app.use(session({
  secret: SESSION_SECRET,
  resave: false,
  saveUninitialized: false,
  // sameSite 'lax' (not 'strict'): the browser must send the cookie when the SSO server redirects back.
  cookie: { httpOnly: true, sameSite: 'lax', secure: APP_URL.startsWith('https:'), maxAge: 8 * 60 * 60 * 1000 },
  // The default MemoryStore is for development. In production use a real store, e.g. connect-redis.
}));

const sso = await createSso({
  issuer: SSO_ISSUER,
  clientId: SSO_CLIENT_ID,
  clientSecret: SSO_CLIENT_SECRET,
  appUrl: APP_URL,
});
app.use(sso.router);

// An API route a React or Vue frontend would call.
app.get('/api/hello', sso.requireLogin, (req, res) => {
  res.json({ message: `Hello, ${req.session.user.name ?? req.session.user.username}!`, roles: req.session.user.roles });
});

// A server-rendered page, to try the flow without a frontend.
app.get('/', (req, res) => {
  const user = req.session.user;
  res.send(page(user
    ? `<h1>Hello, ${escape(user.name ?? user.username)}</h1>
       <p>You're signed in through the BulSU SSO.</p>
       <pre>${escape(JSON.stringify(user, null, 2))}</pre>
       <p><a class="button" href="/auth/logout">Sign out</a></p>`
    : `<h1>BulSU SSO starter (Express)</h1>
       <p>You're not signed in to this app.</p>
       <p><a class="button" href="/auth/login">Sign in with BulSU</a></p>`));
});

app.use((err, req, res, _next) => {
  console.error(err);
  res.status(500).send(page('<h1>Sign-in failed</h1><p>Please try again.</p><p><a href="/">Back</a></p>'));
});

const port = new URL(APP_URL).port || 3000;
app.listen(port, () => console.log(`App on ${APP_URL} (SSO: ${SSO_ISSUER})`));

function escape(value) {
  return String(value ?? '').replace(/[&<>"']/g, (c) =>
    ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

function page(body) {
  return `<!doctype html><html lang="en"><head><meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1"><title>BulSU SSO starter</title>
<style>body{font:16px/1.5 system-ui,sans-serif;max-width:720px;margin:40px auto;padding:0 16px;color:#1c1f24}
a.button{display:inline-block;padding:10px 16px;border-radius:8px;background:#7a1f2b;color:#fff;text-decoration:none}
pre{background:#f3f4f6;padding:12px;border-radius:8px;overflow-x:auto}</style></head><body>${body}</body></html>`;
}
