<?php

namespace Tests\Feature\Sso;

use App\Models\SignIn;
use App\Models\User;
use App\Sso\OAuth\SigningKey;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use phpseclib4\Crypt\RSA;
use Tests\Support\OAuthFlow;
use Tests\TestCase;

class ConformanceLogoutTest extends TestCase
{
    use OAuthFlow;

    private const RETURN_URI = 'https://library.test/signed-out';

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Http::fake();
    }

    /** @return array{0: User, 1: array, 2: array} the user, the app, its token response, signed in to the SSO and the app */
    private function signedIn(): array
    {
        $user = User::factory()->create();
        $app = $this->registerApp([
            'name' => 'Library',
            'redirect_uris' => 'https://library.test/cb',
            'backchannel_logout_uri' => 'https://library.test/backchannel-logout',
            'post_logout_redirect_uris' => self::RETURN_URI,
        ]);
        $this->signInToSso($user);
        $verifier = Str::random(64);
        $code = $this->codeFrom($this->authorize($app['client'], [
            'state' => 's', 'nonce' => 'n', 'code_challenge' => $this->challenge($verifier),
        ]));
        $tokens = $this->exchange($app['client'], $app['secret'], $code, $verifier)->assertOk()->json();

        return [$user, $app, $tokens];
    }

    private function logout(array $params): \Illuminate\Testing\TestResponse
    {
        return $this->get('/connect/logout?'.http_build_query($params, '', '&', PHP_QUERY_RFC3986));
    }

    private function assertRefused(\Illuminate\Testing\TestResponse $response): void
    {
        $response->assertStatus(400)
            ->assertHeader('Cache-Control')
            ->assertSee("This sign-out request isn't valid.", false);
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertAuthenticated();
        $this->assertNotNull(session('sso.sid'));
        $this->assertSame(1, SignIn::count());
        Http::assertNothingSent();
    }

    public function test_a_valid_hint_and_a_registered_address_sign_out_and_redirect_with_state(): void
    {
        [, $app, $tokens] = $this->signedIn();

        $this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => self::RETURN_URI, 'state' => 'xyz'])
            ->assertRedirect(self::RETURN_URI.'?state=xyz');

        $this->assertGuest();
        $this->assertSame(0, SignIn::count());
    }

    public function test_logout_without_state_redirects_without_a_state_parameter(): void
    {
        [, , $tokens] = $this->signedIn();

        $response = $this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => self::RETURN_URI]);

        $response->assertRedirect(self::RETURN_URI);
        $this->assertStringNotContainsString('state', $response->headers->get('Location'));
    }

    public function test_a_valid_hint_without_an_address_goes_to_the_login_page(): void
    {
        [, , $tokens] = $this->signedIn();

        $this->logout(['id_token_hint' => $tokens['id_token']])->assertRedirect('/login?logout');

        $this->assertGuest();
    }

    public function test_no_parameters_or_only_state_sign_out_and_go_to_the_login_page(): void
    {
        $this->signedIn();
        $this->logout([])->assertRedirect('/login?logout');
        $this->assertGuest();

        $this->signedIn();
        $this->logout(['state' => 'abc'])->assertRedirect('/login?logout');
        $this->assertGuest();
    }

    public function test_an_address_without_a_hint_is_refused(): void
    {
        $this->signedIn();

        $this->assertRefused($this->logout(['post_logout_redirect_uri' => self::RETURN_URI, 'state' => 'x']));
    }

    public function test_an_altered_hint_is_refused(): void
    {
        [, , $tokens] = $this->signedIn();
        [$header, , $signature] = explode('.', $tokens['id_token']);
        $claims = $this->claims($tokens['id_token']);
        $claims['sub'] = '999';
        $payload = rtrim(strtr(base64_encode(json_encode($claims)), '+/', '-_'), '=');

        $this->assertRefused($this->logout([
            'id_token_hint' => "{$header}.{$payload}.{$signature}",
            'post_logout_redirect_uri' => self::RETURN_URI,
        ]));
    }

    public function test_a_hint_signed_by_another_key_is_refused(): void
    {
        [, , $tokens] = $this->signedIn();
        $forged = JWT::encode($this->claims($tokens['id_token']), (string) RSA::createKey(2048), 'RS256', 'other-kid');

        $this->assertRefused($this->logout(['id_token_hint' => $forged, 'post_logout_redirect_uri' => self::RETURN_URI]));
    }

    public function test_a_hint_with_alg_none_is_refused(): void
    {
        [, , $tokens] = $this->signedIn();
        $b64 = fn (array $part) => rtrim(strtr(base64_encode(json_encode($part)), '+/', '-_'), '=');
        $unsigned = $b64(['alg' => 'none', 'typ' => 'JWT']).'.'.$b64($this->claims($tokens['id_token'])).'.';

        $this->assertRefused($this->logout(['id_token_hint' => $unsigned, 'post_logout_redirect_uri' => self::RETURN_URI]));
    }

    public function test_an_unregistered_address_is_refused(): void
    {
        [, , $tokens] = $this->signedIn();

        $this->assertRefused($this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => 'https://evil.test/', 'state' => 'x']));
    }

    public function test_an_address_registered_only_by_another_app_is_refused(): void
    {
        [, , $tokens] = $this->signedIn();
        $this->registerApp(['name' => 'Other', 'post_logout_redirect_uris' => 'https://other.test/signed-out']);

        $response = $this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => 'https://other.test/signed-out']);

        $this->assertNull($response->headers->get('Location'));
        $this->assertRefused($response);
    }

    public function test_a_registered_address_with_a_query_added_is_refused(): void
    {
        [, , $tokens] = $this->signedIn();

        $this->assertRefused($this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => self::RETURN_URI.'?foo=bar']));
    }

    public function test_an_address_sent_as_a_list_is_refused(): void
    {
        [, , $tokens] = $this->signedIn();

        $this->assertRefused($this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => [self::RETURN_URI]]));
    }

    public function test_a_client_id_that_differs_from_the_hints_audience_is_refused(): void
    {
        [, , $tokens] = $this->signedIn();
        $other = $this->registerApp(['name' => 'Other']);

        $this->assertRefused($this->logout([
            'id_token_hint' => $tokens['id_token'],
            'client_id' => $other['client']->id,
            'post_logout_redirect_uri' => self::RETURN_URI,
        ]));
    }

    public function test_a_hint_for_a_revoked_app_is_refused(): void
    {
        [, $app, $tokens] = $this->signedIn();
        $app['client']->forceFill(['revoked' => true])->save();

        $this->assertRefused($this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => self::RETURN_URI]));
    }

    public function test_a_logout_token_is_refused_as_a_hint(): void
    {
        [$user, $app, $tokens] = $this->signedIn();
        $logoutToken = app(SigningKey::class)->sign([
            'iss' => config('sso.issuer'), 'sub' => (string) $user->id, 'aud' => $app['client']->id,
            'iat' => time(), 'exp' => time() + 120, 'jti' => (string) Str::uuid(), 'sid' => 'abc',
            'events' => ['http://schemas.openid.net/event/backchannel-logout' => new \stdClass],
        ], ['typ' => 'logout+jwt']);

        $this->assertRefused($this->logout(['id_token_hint' => $logoutToken]));
    }

    public function test_an_access_token_is_refused_as_a_hint(): void
    {
        [, , $tokens] = $this->signedIn();

        $this->assertRefused($this->logout(['id_token_hint' => $tokens['access_token']]));
    }

    public function test_a_hint_about_someone_else_is_refused_and_leaves_the_person_signed_in(): void
    {
        [, , $tokens] = $this->signedIn();
        $this->signInToSso(User::factory()->create());
        $this->assertSame(1, SignIn::count());

        $this->assertRefused($this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => self::RETURN_URI]));
    }

    public function test_a_valid_hint_without_an_sso_session_still_redirects(): void
    {
        [, , $tokens] = $this->signedIn();
        $this->post('/logout');
        $this->flushSession();
        Http::fake();

        $this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => self::RETURN_URI, 'state' => 's'])
            ->assertRedirect(self::RETURN_URI.'?state=s');
        $this->logout(['id_token_hint' => $tokens['id_token']])->assertRedirect('/login?logout');
    }

    public function test_the_error_page_offers_sign_out_or_login_and_never_links_the_request_address(): void
    {
        [$user] = $this->signedIn();

        $page = $this->logout(['post_logout_redirect_uri' => 'https://evil.test/'])->assertStatus(400);
        $page->assertSee('action="'.url('/logout').'"', false)->assertSee('name="_token"', false)->assertSee($user->username);
        $this->assertStringNotContainsString('evil.test', $page->getContent());

        $this->flushSession();
        $this->app['auth']->forgetGuards();
        $this->logout(['post_logout_redirect_uri' => 'https://evil.test/'])->assertStatus(400)
            ->assertSee('href="'.url('/login').'"', false)->assertDontSee('evil.test');
    }

    public function test_after_logout_a_prompt_none_request_returns_an_error(): void
    {
        [, $app, $tokens] = $this->signedIn();
        $this->logout(['id_token_hint' => $tokens['id_token']])->assertRedirect('/login?logout');

        $query = $this->redirectQuery($this->authorize($app['client'], [
            'prompt' => 'none', 'state' => 's', 'code_challenge' => $this->challenge(Str::random(64)),
        ]));

        $this->assertSame('login_required', $query['error']);
    }

    public function test_an_expired_id_token_is_still_accepted_as_a_hint(): void
    {
        [, , $tokens] = $this->signedIn();
        $this->travel(1)->hours();

        $this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => self::RETURN_URI])
            ->assertRedirect(self::RETURN_URI);

        $this->assertSame(0, SignIn::count());
    }

    public function test_back_channel_notification_is_sent_before_the_redirect_is_followed(): void
    {
        [, $app, $tokens] = $this->signedIn();

        $this->logout(['id_token_hint' => $tokens['id_token'], 'post_logout_redirect_uri' => self::RETURN_URI])
            ->assertRedirect(self::RETURN_URI);

        Http::assertSent(function (HttpRequest $request) {
            if ($request->url() !== 'https://library.test/backchannel-logout') {
                return false;
            }
            $jwt = $request['logout_token'];
            $raw = base64_decode(strtr(explode('.', $jwt)[1], '-_', '+/'));

            return str_contains(str_replace('\/', '/', $raw), '"events":{"http://schemas.openid.net/event/backchannel-logout":{}}')
                && $this->claims($jwt)['iat'] <= time();
        });
        Http::assertSentCount(1);
    }
}
