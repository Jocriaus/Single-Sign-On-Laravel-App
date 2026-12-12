<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;

class SsoCheck extends Command
{
    protected $signature = 'sso:check';

    protected $description = 'Check the settings that must be safe in production (run it when deploying)';

    /** Issuer hosts of a developer's own machine (host.docker.internal: the conformance suite's address for it). */
    private const LOCAL_HOSTS = ['localhost', '127.0.0.1', 'host.docker.internal'];

    /** The password database/seeders/SsoSeeder.php gives the built-in admin, published in the README. */
    private const SEEDED_ADMIN_PASSWORD = 'password123';

    public function handle(): int
    {
        $issuer = (string) config('sso.issuer');
        $production = app()->environment('production');

        // A copied .env.example keeps APP_ENV=local: on a server others can reach that must fail, not pass.
        if (! $production) {
            if (in_array(strtolower((string) parse_url($issuer, PHP_URL_HOST)), self::LOCAL_HOSTS, true)) {
                $this->line('Not production: nothing to check.');

                return self::SUCCESS;
            }
            $this->error('APP_ENV must be production on a server other people can reach (is '.app()->environment().').');
        }

        $problems = self::problems(
            $issuer,
            (bool) config('session.secure'),
            (bool) config('app.debug'),
            (string) config('sso.admin_client_secret'),
        );
        if (($admin = User::findByUsername('admin')) !== null && Hash::check(self::SEEDED_ADMIN_PASSWORD, $admin->password)) {
            $problems[] = 'The built-in admin account still has its published default password. Sign in as admin and choose a new one.';
        }

        if (trim((string) config('sso.trusted_proxies')) === '') {
            $this->line('Note: SSO_TRUSTED_PROXIES is not set. If this server is behind a reverse proxy, set it, or every visitor will share one rate limit.');
        }
        if ((int) config('sso.rate_limit.login_per_minute') === 30) {
            $this->line('Note: SSO_RATE_LIMIT_LOGIN is 30 sign-in attempts per minute per network address. Raise it if many people share one public address, such as a campus network.');
        }

        if ($problems === [] && $production) {
            $this->info('Production settings look safe.');

            return self::SUCCESS;
        }

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        return self::FAILURE;
    }

    /** @return list<string> */
    public static function problems(string $issuer, bool $secureCookie, bool $debug, string $adminClientSecret): array
    {
        $problems = [];

        if (! str_starts_with(strtolower($issuer), 'https://')) {
            $problems[] = "SSO_ISSUER must be the public https:// address of this server (is $issuer).";
        }
        $host = strtolower((string) parse_url($issuer, PHP_URL_HOST));
        if (in_array($host, ['localhost', '127.0.0.1'], true)) {
            $problems[] = 'SSO_ISSUER must be the public address of this server, not localhost.';
        }
        if (! $secureCookie) {
            $problems[] = 'SESSION_SECURE_COOKIE must be true so the SSO session cookie is only sent over HTTPS.';
        }
        if ($debug) {
            $problems[] = 'APP_DEBUG must be false in production.';
        }
        if ($adminClientSecret !== '' && (strlen($adminClientSecret) < 24
            || in_array(strtolower($adminClientSecret), ['change-me', 'changeme', 'secret', 'password'], true))) {
            $problems[] = 'SSO_ADMIN_CLIENT_SECRET must be a random value of at least 24 characters (or unset).';
        }

        return $problems;
    }
}
