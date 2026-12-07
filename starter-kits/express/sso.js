// BulSU SSO for Express. Copy this file into your app.
//
// Gives you:
//   GET  /auth/login                 send the browser to the SSO login page (?returnTo=/some/path to come back there)
//   GET  /auth/callback              where the SSO server sends the browser back; starts this app's session
//   GET  /auth/logout                end this app's session and the SSO session
//   GET  /auth/me                    the signed-in user as JSON, or 401 (for React / Vue frontends)
//   POST /auth/backchannel-logout    called by the SSO server when the user signs out of another app
//   requireLogin                     middleware for your own routes
//
// The tokens stay on this server. The browser only gets this app's session cookie.
import express from 'express';
import * as oidc from 'openid-client';
import { createRemoteJWKSet, jwtVerify } from 'jose';

const BACKCHANNEL_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

/**
 * @param {object} options
 * @param {string} options.issuer        the SSO server, e.g. https://sso.bulsu.edu.ph
 * @param {string} options.clientId      from the SSO admin console
 * @param {string} options.clientSecret  from the SSO admin console (shown once)
 * @param {string} options.appUrl        this app's public address, e.g. https://library.bulsu.edu.ph
 * @param {string} [options.scope]       default "openid profile email"
 * @param {(claims: object) => object | Promise<object>} [options.toUser]
 *        turns the ID token claims into what you keep in req.session.user (look up your own users table here)
 * @param {{add(sid: string): Promise<void>, has(sid: string): Promise<boolean>}} [options.signedOutSessions]
 *        where single-logout notices are kept; the default is in memory (one app process only, see README)
 */
export async function createSso({
  issuer, clientId, clientSecret, appUrl,
  scope = 'openid profile email',
  toUser = defaultUser,
  signedOutSessions = memorySignedOutSessions(),
}) {
  const issuerUrl = new URL(issuer);
  // Reads /.well-known/openid-configuration. Plain http is allowed only for local development.
  const config = await oidc.discovery(issuerUrl, clientId, clientSecret, undefined,
    issuerUrl.protocol === 'http:' ? { execute: [oidc.allowInsecureRequests] } : undefined);
  const server = config.serverMetadata();
  const keys = createRemoteJWKSet(new URL(server.jwks_uri));
  const redirectUri = new URL('/auth/callback', appUrl).href;
  const router = express.Router();

  // A user who signed out of the SSO (from any app) loses this app's session on their next request.
  router.use(async (req, res, next) => {
    const sid = req.session?.sso?.sid;
    if (sid && await signedOutSessions.has(sid)) {
      await regenerateSession(req); // an empty session: the user is signed out of this app
    }
    next();
  });

  router.get('/auth/login', async (req, res) => {
    const codeVerifier = oidc.randomPKCECodeVerifier();
    const state = oidc.randomState();
    const nonce = oidc.randomNonce();
    req.session.ssoLogin = { codeVerifier, state, nonce, returnTo: localPath(req.query.returnTo) };
    const url = oidc.buildAuthorizationUrl(config, {
      redirect_uri: redirectUri,
      scope,
      state,
      nonce,
      code_challenge: await oidc.calculatePKCECodeChallenge(codeVerifier),
      code_challenge_method: 'S256',
    });
    res.redirect(url.href);
  });

  router.get('/auth/callback', async (req, res) => {
    const login = req.session.ssoLogin;
    if (!login) return res.redirect('/');
    delete req.session.ssoLogin;
    const tokens = await oidc.authorizationCodeGrant(config, new URL(req.originalUrl, appUrl), {
      pkceCodeVerifier: login.codeVerifier,
      expectedState: login.state,
      expectedNonce: login.nonce,
    });
    const claims = tokens.claims();
    const user = await toUser(claims);
    if (!user) return res.status(403).send('Your BulSU account has no access to this app.');
    await regenerateSession(req); // new session id after sign-in
    req.session.user = user;
    req.session.sso = { sid: claims.sid, idToken: tokens.id_token };
    res.redirect(login.returnTo);
  });

  // A plain link so frontends can use window.location. The worst a third-party site can do with it is sign you out.
  router.get('/auth/logout', async (req, res) => {
    const idToken = req.session?.sso?.idToken;
    await destroySession(req);
    if (!idToken) return res.redirect('/');
    res.redirect(oidc.buildEndSessionUrl(config, {
      id_token_hint: idToken,
      post_logout_redirect_uri: new URL('/', appUrl).href,
    }).href);
  });

  router.get('/auth/me', (req, res) => {
    if (!req.session?.user) return res.status(401).json({ error: 'not_signed_in', login: '/auth/login' });
    res.json(req.session.user);
  });

  // OpenID Connect Back-Channel Logout: the SSO server tells us a user signed out. No cookies, no CSRF token:
  // the signed logout_token is the proof.
  router.post('/auth/backchannel-logout', express.urlencoded({ extended: false }), async (req, res) => {
    res.set('Cache-Control', 'no-store');
    try {
      const { payload } = await jwtVerify(String(req.body?.logout_token ?? ''), keys, {
        issuer: server.issuer,
        audience: clientId,
        typ: 'logout+jwt',
        maxTokenAge: '5 minutes',
        requiredClaims: ['iat', 'jti', 'sid', 'events'],
      });
      if (!payload.events?.[BACKCHANNEL_EVENT] || 'nonce' in payload) throw new Error('not a logout token');
      await signedOutSessions.add(payload.sid);
      res.sendStatus(200);
    } catch {
      res.status(400).json({ error: 'invalid_request' });
    }
  });

  /** Lets signed-in users through. Others get 401 (API calls) or go to the SSO login page (pages). */
  function requireLogin(req, res, next) {
    if (req.session?.user) return next();
    if (req.originalUrl.startsWith('/api/') || req.accepts(['html', 'json']) === 'json') {
      return res.status(401).json({ error: 'not_signed_in', login: '/auth/login' });
    }
    res.redirect('/auth/login?returnTo=' + encodeURIComponent(req.originalUrl));
  }

  return { router, requireLogin };
}

/** What the SSO tells every app about the user. Replace with a lookup in your own users table if you have one. */
function defaultUser(claims) {
  return {
    id: claims.sub, // stable SSO user id; store this, not the username
    username: claims.preferred_username,
    name: claims.name,
    email: claims.email,
    roles: claims.roles ?? [],
    userType: claims.user_type,
  };
}

/**
 * Remembers signed-out SSO sessions for a day (longer than any app session lasts).
 * Only works while this app runs as a single process; with several (PM2 cluster, several servers) use a
 * shared store such as Redis with the same two methods.
 */
export function memorySignedOutSessions(keepForMs = 24 * 60 * 60 * 1000) {
  const signedOut = new Map();
  return {
    async add(sid) {
      const now = Date.now();
      for (const [key, until] of signedOut) if (until < now) signedOut.delete(key);
      signedOut.set(sid, now + keepForMs);
    },
    async has(sid) {
      return (signedOut.get(sid) ?? 0) > Date.now();
    },
  };
}

/** Only same-site paths, so ?returnTo= can't send users to another site after sign-in. */
function localPath(value) {
  return typeof value === 'string' && value.startsWith('/') && !value.startsWith('//') && !value.startsWith('/\\')
    ? value : '/';
}

function regenerateSession(req) {
  return new Promise((resolve, reject) => req.session.regenerate((err) => (err ? reject(err) : resolve())));
}

function destroySession(req) {
  return new Promise((resolve) => {
    if (!req.session) return resolve();
    req.session.destroy(() => resolve());
  });
}
