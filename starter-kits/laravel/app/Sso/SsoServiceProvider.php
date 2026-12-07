<?php

namespace App\Sso;

use Illuminate\Auth\Events\Authenticated;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

/**
 * Wires the BulSU SSO into the app: the SSO client, the routes, and the single-logout check.
 * Register it in bootstrap/providers.php (Laravel 11+) or config/app.php "providers" (Laravel 10).
 */
class SsoServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(SsoClient::class, fn ($app) => new SsoClient($app['config']->get('sso')));
    }

    public function boot(): void
    {
        // Single logout: checked whenever Laravel loads the signed-in user from the session.
        Event::listen(Authenticated::class, [EndSignedOutSsoSession::class, 'handle']);

        Route::middleware('web')->group(function () {
            Route::get('/sso/login', [SsoController::class, 'redirect'])->name('sso.login');
            Route::get('/sso/callback', [SsoController::class, 'callback'])->name('sso.callback');
            Route::get('/sso/logout', [SsoController::class, 'logout'])->name('sso.logout');
        });

        // Called by the SSO server, not a browser: no session, no CSRF token (the signed logout_token is the proof).
        Route::post('/sso/backchannel-logout', [SsoController::class, 'backchannelLogout'])->name('sso.backchannel-logout');
    }
}
