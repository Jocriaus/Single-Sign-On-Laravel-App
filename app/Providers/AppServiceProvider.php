<?php

namespace App\Providers;

use App\Models\Client;
use App\Sso\OAuth\AccessToken;
use App\Sso\OAuth\AccessTokenRepository;
use App\Sso\OAuth\AuthCodeRepository;
use App\Sso\OAuth\IdTokenResponse;
use App\Sso\OAuth\Scopes;
use App\Sso\OAuth\SignInContext;
use App\Sso\TrustedProxies;
use App\Sso\OAuth\SigningKey;
use Carbon\CarbonInterval;
use Dedoc\Scramble\Scramble;
use Dedoc\Scramble\Support\Generator\OpenApi;
use Dedoc\Scramble\Support\Generator\SecurityScheme;
use Dedoc\Scramble\Support\Generator\SecuritySchemes\OAuthFlow;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Passport\Bridge;
use Laravel\Passport\Passport;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        Passport::ignoreRoutes();
        $this->app->singleton(SigningKey::class);
        $this->app->singleton(SignInContext::class);

        // Passport builds its grants and authorization server from these container bindings.
        $this->app->bind(Bridge\AccessTokenRepository::class, AccessTokenRepository::class);
        $this->app->bind(Bridge\AuthCodeRepository::class, AuthCodeRepository::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Passport::useClientModel(Client::class);
        Passport::useAccessTokenEntity(AccessToken::class);
        Passport::useAuthorizationServerResponseType(new IdTokenResponse);
        Passport::tokensCan([
            'openid' => 'Verify your identity',
            'profile' => 'View your name and account type',
            'email' => 'View your email address',
            Scopes::ADMIN => 'Administer this single sign-on server',
        ]);
        Passport::tokensExpireIn(CarbonInterval::minutes(config('sso.access_token_minutes')));
        Passport::refreshTokensExpireIn(CarbonInterval::hours(config('sso.refresh_token_hours')));

        // Here rather than in bootstrap/app.php: config is loaded by now, so this also works after config:cache.
        if (($proxies = TrustedProxies::parse((string) config('sso.trusted_proxies'))) !== null) {
            TrustProxies::at($proxies);
        }

        RateLimiter::for('sso-login', fn (Request $request) => $this->perAddress($request, 'login_per_minute'));
        RateLimiter::for('sso-token', fn (Request $request) => $this->perAddress($request, 'token_per_minute'));
        // Per account: a hijacked session must not guess the current password to make itself the owner.
        RateLimiter::for('sso-password-change', fn (Request $request) => Limit::perMinute(10)
            ->by('user:'.$request->user()?->getKey())->response($this->tooManyAttempts(...)));
        // Runs for every request (bootstrap/app.php), so calls without a valid token and calls to an address under
        // /api that matches no route are counted too; it limits only /api and /userinfo, in one count per address.
        RateLimiter::for('sso-api', function (Request $request) {
            if (! $request->is('api', 'api/*', 'userinfo')) {
                return Limit::none();
            }
            $limit = Limit::perMinute((int) config('sso.rate_limit.api_per_minute'))->by((string) $request->ip());

            // /api answers 429 in its envelope (bootstrap/app.php); /userinfo in the small JSON of its other errors.
            return $request->is('userinfo')
                ? $limit->response(fn (Request $request, array $headers) => response()->json(['error' => 'too_many_requests'], 429, $headers))
                : $limit;
        });

        Scramble::configure()->withDocumentTransformers(function (OpenApi $openApi) {
            $openApi->secure(SecurityScheme::oauth2()->flow('authorizationCode', function (OAuthFlow $flow) {
                $issuer = config('sso.issuer');
                $flow->authorizationUrl("$issuer/oauth2/authorize")->tokenUrl("$issuer/oauth2/token")
                    ->refreshUrl("$issuer/oauth2/token");
                foreach (Scopes::ALLOWED as $scope) {
                    $flow->addScope($scope);
                }
            }));
        });
    }

    private function perAddress(Request $request, string $setting): Limit
    {
        return Limit::perMinute((int) config("sso.rate_limit.$setting"))->by((string) $request->ip())
            ->response($this->tooManyAttempts(...));
    }

    private function tooManyAttempts(Request $request, array $headers): Response
    {
        return response(
            'Too many attempts from your network. Wait a minute and try again.',
            429,
            $headers + ['Content-Type' => 'text/plain; charset=UTF-8'],
        );
    }
}
