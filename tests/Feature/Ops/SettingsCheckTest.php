<?php

namespace Tests\Feature\Ops;

use App\Console\Commands\SsoCheck;
use App\Models\User;
use Tests\TestCase;

class SettingsCheckTest extends TestCase
{
    private function problems(string $issuer = 'https://sso.bulsu.edu.ph', bool $secure = true, bool $debug = false, string $secret = ''): array
    {
        return SsoCheck::problems($issuer, $secure, $debug, $secret);
    }

    public function test_a_clean_production_setup_has_no_problems(): void
    {
        $this->assertSame([], $this->problems());
        $this->assertSame([], $this->problems(secret: str_repeat('x', 24)));
    }

    public function test_issuer_must_be_https(): void
    {
        $this->assertSame(
            ['SSO_ISSUER must be the public https:// address of this server (is http://sso.bulsu.edu.ph).'],
            $this->problems('http://sso.bulsu.edu.ph'),
        );
    }

    public function test_issuer_must_not_be_localhost(): void
    {
        $message = 'SSO_ISSUER must be the public address of this server, not localhost.';
        $this->assertContains($message, $this->problems('https://localhost'));
        $this->assertContains($message, $this->problems('https://127.0.0.1:8443'));
        $this->assertContains($message, $this->problems('http://localhost:8000'));
    }

    public function test_cookie_must_be_secure(): void
    {
        $this->assertSame(
            ['SESSION_SECURE_COOKIE must be true so the SSO session cookie is only sent over HTTPS.'],
            $this->problems(secure: false),
        );
    }

    public function test_debug_must_be_off(): void
    {
        $this->assertSame(['APP_DEBUG must be false in production.'], $this->problems(debug: true));
    }

    public function test_weak_admin_client_secret_is_reported(): void
    {
        $message = 'SSO_ADMIN_CLIENT_SECRET must be a random value of at least 24 characters (or unset).';
        $this->assertSame([$message], $this->problems(secret: 'short'));
        $this->assertSame([$message], $this->problems(secret: 'Change-Me'));
        $this->assertSame([], $this->problems(secret: ''));
    }

    public function test_the_command_exits_0_outside_production(): void
    {
        config(['sso.issuer' => 'http://localhost:8000', 'app.debug' => true]);

        $this->artisan('sso:check')->expectsOutput('Not production: nothing to check.')->assertExitCode(0);
    }

    public function test_outside_production_a_local_issuer_is_not_checked(): void
    {
        $this->seed();   // the built-in admin, with its published password: not checked on a developer's machine
        foreach (['http://127.0.0.1:8000', 'http://host.docker.internal:8000', 'https://LOCALHOST'] as $issuer) {
            config(['sso.issuer' => $issuer, 'app.debug' => true]);

            $this->artisan('sso:check')->expectsOutput('Not production: nothing to check.')->assertExitCode(0);
        }
    }

    public function test_outside_production_a_reachable_issuer_fails_and_lists_the_problems(): void
    {
        config(['sso.issuer' => 'http://sso.bulsu.edu.ph', 'app.debug' => true, 'session.secure' => false]);

        $this->artisan('sso:check')
            ->expectsOutput('APP_ENV must be production on a server other people can reach (is testing).')
            ->expectsOutput('SSO_ISSUER must be the public https:// address of this server (is http://sso.bulsu.edu.ph).')
            ->expectsOutput('SESSION_SECURE_COOKIE must be true so the SSO session cookie is only sent over HTTPS.')
            ->expectsOutput('APP_DEBUG must be false in production.')
            ->doesntExpectOutput('Not production: nothing to check.')
            ->assertExitCode(1);
    }

    public function test_outside_production_a_reachable_issuer_fails_even_when_everything_else_is_safe(): void
    {
        config(['sso.issuer' => 'https://sso.bulsu.edu.ph', 'app.debug' => false, 'session.secure' => true, 'sso.trusted_proxies' => '10.0.0.1']);

        $this->artisan('sso:check')
            ->expectsOutput('APP_ENV must be production on a server other people can reach (is testing).')
            ->doesntExpectOutput('Production settings look safe.')
            ->assertExitCode(1);
    }

    public function test_the_built_in_admin_with_its_published_password_fails_the_check(): void
    {
        $this->seed();
        $this->app['env'] = 'production';
        config(['sso.issuer' => 'https://sso.bulsu.edu.ph', 'app.debug' => false, 'session.secure' => true, 'sso.trusted_proxies' => '10.0.0.1']);
        $message = 'The built-in admin account still has its published default password. Sign in as admin and choose a new one.';

        $this->artisan('sso:check')->expectsOutput($message)->doesntExpectOutput('Production settings look safe.')->assertExitCode(1);

        User::findByUsername('admin')->forceFill(['password' => 'a-password-of-its-own', 'must_change_password' => false])->save();
        $this->artisan('sso:check')->doesntExpectOutput($message)->expectsOutput('Production settings look safe.')->assertExitCode(0);
    }

    public function test_the_command_prints_problems_and_exits_1_in_production(): void
    {
        $this->app['env'] = 'production';
        config(['sso.issuer' => 'https://sso.bulsu.edu.ph', 'app.debug' => true, 'session.secure' => true]);

        $this->artisan('sso:check')
            ->expectsOutput('APP_DEBUG must be false in production.')
            ->assertExitCode(1);
    }

    public function test_the_command_exits_0_for_a_safe_production_setup(): void
    {
        $this->app['env'] = 'production';
        config(['sso.issuer' => 'https://sso.bulsu.edu.ph', 'app.debug' => false, 'session.secure' => true, 'sso.admin_client_secret' => '']);

        $this->artisan('sso:check')->expectsOutput('Production settings look safe.')->assertExitCode(0);
    }

    public function test_production_notes_a_missing_proxy_setting_without_failing(): void
    {
        $this->app['env'] = 'production';
        config(['sso.issuer' => 'https://sso.bulsu.edu.ph', 'app.debug' => false, 'session.secure' => true, 'sso.trusted_proxies' => '']);
        $note = 'Note: SSO_TRUSTED_PROXIES is not set. If this server is behind a reverse proxy, set it, or every visitor will share one rate limit.';

        $this->artisan('sso:check')->expectsOutput($note)->expectsOutput('Production settings look safe.')->assertExitCode(0);
    }

    public function test_production_notes_the_default_sign_in_limit_without_failing(): void
    {
        $this->app['env'] = 'production';
        config(['sso.issuer' => 'https://sso.bulsu.edu.ph', 'app.debug' => false, 'session.secure' => true, 'sso.trusted_proxies' => '10.0.0.1']);
        $note = 'Note: SSO_RATE_LIMIT_LOGIN is 30 sign-in attempts per minute per network address. Raise it if many people share one public address, such as a campus network.';

        config(['sso.rate_limit.login_per_minute' => 30]);
        $this->artisan('sso:check')->expectsOutput($note)->expectsOutput('Production settings look safe.')->assertExitCode(0);

        config(['sso.rate_limit.login_per_minute' => 300]);
        $this->artisan('sso:check')->doesntExpectOutputToContain('SSO_RATE_LIMIT_LOGIN')->assertExitCode(0);
    }

    public function test_no_note_when_proxies_are_trusted(): void
    {
        $this->app['env'] = 'production';
        config(['sso.issuer' => 'https://sso.bulsu.edu.ph', 'app.debug' => false, 'session.secure' => true, 'sso.trusted_proxies' => '10.0.0.1']);

        $this->artisan('sso:check')->doesntExpectOutputToContain('SSO_TRUSTED_PROXIES')->assertExitCode(0);
    }
}
