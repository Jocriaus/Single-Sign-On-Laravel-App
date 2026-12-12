<?php

namespace App\Http\Controllers\OAuth;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\User;
use App\Sso\Logout\BackChannelLogout;
use App\Sso\OAuth\SigningKey;
use DomainException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * RP-initiated logout: an app sends the browser here to sign the user out of the SSO and of every app
 * signed in from this browser session, or from the SSO session its id_token_hint names. A request that can't be
 * trusted gets an error page, never a redirect.
 */
class EndSessionController extends Controller
{
    public function __invoke(Request $request, BackChannelLogout $logout, SigningKey $key): RedirectResponse|Response
    {
        $hint = $request->input('id_token_hint');
        $uri = $request->input('post_logout_redirect_uri');
        $state = $request->input('state');

        if ($uri !== null && ! is_string($uri)) {
            return $this->refuse($request);
        }

        $client = null;
        $claims = null;
        if ($hint !== null) {
            $claims = is_string($hint) ? $this->verifiedHint($hint, $request, $key) : null;
            $client = $claims === null ? null : Client::findById($claims['aud']);
            if ($client === null || $client->revoked) {
                return $this->refuse($request);
            }
            $user = $request->user();
            if ($user !== null && (string) $user->getKey() !== (string) $claims['sub']) {
                return $this->refuse($request);
            }
        }

        // A return address needs a trusted hint, and must be one the app registered, exactly as written.
        if ($uri !== null && ($client === null || ! in_array($uri, $client->post_logout_redirect_uris ?? [], true))) {
            return $this->refuse($request);
        }

        // The hint names the SSO session the app was signed in from: its app sign-ins end even when this
        // browser's SSO session has already idled out (using an app does not keep it alive).
        if ($claims !== null && ($hinted = User::find($claims['sub'])) !== null) {
            $logout->signOutSession($hinted, $claims['sid']);
        }
        $logout->endBrowserSession($request);

        if ($uri === null) {
            return redirect('/login?logout');
        }

        if (is_string($state) && $state !== '') {
            $uri .= (str_contains($uri, '?') ? '&' : '?').http_build_query(['state' => $state], '', '&', PHP_QUERY_RFC3986);
        }

        return redirect()->away($uri);
    }

    /**
     * The claims of an ID token this server issued, expired or not; null for anything else: another key,
     * no signature, another issuer, a logout or access token, or a client_id that is not the token's audience.
     *
     * @return array{sub: string, aud: string}|null
     */
    private function verifiedHint(string $hint, Request $request, SigningKey $key): ?array
    {
        try {
            $claims = $key->decode($hint, allowExpired: true);
        } catch (UnexpectedValueException|DomainException|InvalidArgumentException) {
            return null;
        }

        $clientId = $request->input('client_id');
        $valid = ($claims['iss'] ?? null) === config('sso.issuer')
            && is_string($claims['aud'] ?? null)
            && is_string($claims['sub'] ?? null)
            && is_string($claims['sid'] ?? null)
            && ! array_key_exists('events', $claims)
            && ! array_key_exists('scope', $claims)
            && ! array_key_exists('scopes', $claims)
            && ($clientId === null || $clientId === $claims['aud']);

        return $valid ? $claims : null;
    }

    private function refuse(Request $request): Response
    {
        return response()->view('logout-error', ['username' => $request->user()?->username], 400)
            ->header('Cache-Control', 'no-store');
    }
}
