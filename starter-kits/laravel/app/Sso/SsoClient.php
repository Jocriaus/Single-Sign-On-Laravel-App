<?php

namespace App\Sso;

use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * Talks to the BulSU SSO server: builds the sign-in and sign-out URLs, exchanges the authorization code and
 * verifies the ID token and back-channel logout tokens against the server's published keys.
 */
class SsoClient
{
    public const BACKCHANNEL_EVENT = 'http://schemas.openid.net/event/backchannel-logout';

    public function __construct(private array $config)
    {
    }

    public function authorizationUrl(string $state, string $nonce, string $codeVerifier): string
    {
        return $this->metadata()['authorization_endpoint'].'?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $this->config['client_id'],
            'redirect_uri' => $this->config['redirect_uri'],
            'scope' => $this->config['scopes'],
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge' => self::base64url(hash('sha256', $codeVerifier, true)),
            'code_challenge_method' => 'S256',
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** Exchanges the authorization code for tokens (the client secret goes in the request body). */
    public function exchangeCode(string $code, string $codeVerifier): array
    {
        return Http::asForm()->acceptJson()->post($this->metadata()['token_endpoint'], [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->config['redirect_uri'],
            'code_verifier' => $codeVerifier,
            'client_id' => $this->config['client_id'],
            'client_secret' => $this->config['client_secret'],
        ])->throw()->json();
    }

    /** Checks the ID token's signature, issuer, audience, expiry and nonce, and returns its claims. */
    public function verifyIdToken(string $idToken, string $nonce): array
    {
        $claims = $this->verify($idToken);
        if (! hash_equals($nonce, (string) ($claims['nonce'] ?? ''))) {
            throw new RuntimeException('The ID token was not issued for this sign-in.');
        }

        return $claims;
    }

    /** Checks a back-channel logout token (OpenID Connect Back-Channel Logout 1.0) and returns its claims. */
    public function verifyLogoutToken(string $logoutToken): array
    {
        $header = json_decode(self::base64urlDecode(explode('.', $logoutToken)[0]), true);
        if (($header['typ'] ?? null) !== 'logout+jwt') {
            throw new RuntimeException('Not a logout token.');
        }
        $claims = $this->verify($logoutToken);
        if (! isset($claims['events'][self::BACKCHANNEL_EVENT]) || isset($claims['nonce'])
            || empty($claims['sid']) || empty($claims['jti']) || empty($claims['iat'])
            || $claims['iat'] < time() - 300) {
            throw new RuntimeException('Not a valid logout token.');
        }

        return $claims;
    }

    public function endSessionUrl(string $idTokenHint): string
    {
        return $this->metadata()['end_session_endpoint'].'?'.http_build_query([
            'id_token_hint' => $idTokenHint,
            'client_id' => $this->config['client_id'],
            'post_logout_redirect_uri' => $this->config['post_logout_redirect_uri'],
        ], '', '&', PHP_QUERY_RFC3986);
    }

    /** The server's discovery document, cached for an hour. */
    public function metadata(): array
    {
        return Cache::remember('sso:metadata', 3600, fn () => Http::acceptJson()
            ->get(rtrim($this->config['issuer'], '/').'/.well-known/openid-configuration')
            ->throw()->json());
    }

    /** Signature (RS256, server keys), expiry, issuer and audience. Returns the claims as arrays. */
    private function verify(string $jwt): array
    {
        JWT::$leeway = 60; // tolerate small clock differences between servers
        try {
            $decoded = JWT::decode($jwt, $this->keys());
        } catch (Throwable $e) {
            // The server may have started signing with a new key: fetch the key set once more.
            Cache::forget('sso:jwks');
            $decoded = JWT::decode($jwt, $this->keys());
        }
        $claims = json_decode(json_encode($decoded), true);

        if (($claims['iss'] ?? null) !== $this->metadata()['issuer']) {
            throw new RuntimeException('Token from the wrong issuer.');
        }
        if (! in_array($this->config['client_id'], (array) ($claims['aud'] ?? []), true)) {
            throw new RuntimeException('Token issued for another app.');
        }

        return $claims;
    }

    private function keys(): array
    {
        $jwks = Cache::remember('sso:jwks', 3600, fn () => Http::acceptJson()
            ->get($this->metadata()['jwks_uri'])->throw()->json());

        return JWK::parseKeySet($jwks, 'RS256');
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private static function base64urlDecode(string $value): string
    {
        return (string) base64_decode(strtr($value, '-_', '+/'), true);
    }
}
