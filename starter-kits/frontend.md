# React and Vue frontends

BulSU frontends don't talk to the SSO server themselves. The backend (Laravel or Express) signs the user in and
keeps the tokens; the browser only has the backend's session cookie. That keeps tokens away from JavaScript and
means one setup for every frontend.

What the frontend does:

| To | Do | Express kit | Laravel kit |
|----|----|-------------|-------------|
| Sign in | Full page change to the backend | `/auth/login?returnTo=/path` | `/sso/login?return_to=/path` |
| Know who's signed in | `GET` with cookies | `/auth/me` (401 if not) | your own route, for example `/api/user` with Sanctum |
| Call the API | Requests with cookies; on 401, sign in again | | Sanctum SPA setup as before |
| Sign out | Full page change to the backend | `/auth/logout` | `/sso/logout` |

Use full page changes (`window.location.href = ...`) for sign-in and sign-out, not `fetch`: they go through
the SSO login page and back.

## Serve the frontend and backend from one origin

Cookies are simplest when the frontend and its backend share an origin. In development, let Vite forward
backend paths:

```js
// vite.config.js
export default {
  server: {
    proxy: {
      '/auth': 'http://localhost:3000', // Express kit (Laravel: '/sso' and '/api' to http://localhost:8001)
      '/api': 'http://localhost:3000',
    },
  },
};
```

In production, serve the built frontend from the backend or put both behind one reverse proxy. With Laravel
Sanctum on a separate subdomain, keep your existing `SANCTUM_STATEFUL_DOMAINS` and `withCredentials` setup.

## React

```jsx
import { useEffect, useState } from 'react';

export function useCurrentUser() {
  const [state, setState] = useState({ loading: true, user: null });
  useEffect(() => {
    fetch('/auth/me', { credentials: 'include' })
      .then((res) => (res.ok ? res.json() : null))
      .then((user) => setState({ loading: false, user }));
  }, []);
  return state;
}

export const signIn = () => {
  window.location.href = '/auth/login?returnTo=' + encodeURIComponent(location.pathname + location.search);
};
export const signOut = () => {
  window.location.href = '/auth/logout';
};

// Wrap API calls: a 401 means the session ended (for example the user signed out in another app).
export async function api(path, options = {}) {
  const res = await fetch(path, { credentials: 'include', ...options });
  if (res.status === 401) signIn();
  return res;
}
```

## Vue

```js
// useCurrentUser.js
import { ref } from 'vue';

const user = ref(null);
const loading = ref(true);
let request; // one request, shared by every component

export function useCurrentUser() {
  request ??= fetch('/auth/me', { credentials: 'include' })
    .then((res) => (res.ok ? res.json() : null))
    .then((data) => { user.value = data; loading.value = false; });
  return { user, loading };
}

export const signIn = () => {
  window.location.href = '/auth/login?returnTo=' + encodeURIComponent(location.pathname + location.search);
};
export const signOut = () => {
  window.location.href = '/auth/logout';
};
```

For a Laravel backend, swap the paths: `/sso/login?return_to=`, `/sso/logout`, and your own "current user" route.
