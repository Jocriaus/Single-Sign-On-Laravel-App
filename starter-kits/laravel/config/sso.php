<?php

// BulSU SSO settings. Values come from .env (see the starter kit README).
return [

    // The SSO server, e.g. https://sso.bulsu.edu.ph
    'issuer' => env('SSO_ISSUER', 'http://localhost:8000'),

    // From the SSO admin console (Apps > Register app). The secret is shown only once.
    'client_id' => env('SSO_CLIENT_ID'),
    'client_secret' => env('SSO_CLIENT_SECRET'),

    // Register these three addresses with the app in the SSO admin console.
    'redirect_uri' => env('SSO_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/sso/callback'),
    'post_logout_redirect_uri' => env('SSO_POST_LOGOUT_REDIRECT_URI', rtrim((string) env('APP_URL', 'http://localhost'), '/').'/'),
    // Single logout: APP_URL/sso/backchannel-logout

    'scopes' => env('SSO_SCOPES', 'openid profile email'),

    // Where users land after signing in, unless they were on their way somewhere else.
    'home' => env('SSO_HOME', '/'),

    // Create a local user the first time someone signs in. Off by default: only people who already
    // have an account in this app (matched by email, then remembered by SSO id) can sign in.
    'create_users' => (bool) env('SSO_CREATE_USERS', false),
];
