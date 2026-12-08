<?php

namespace Tests\Feature\Docs;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

class StarterKitsTest extends TestCase
{
    private function root(): string
    {
        return dirname(__DIR__, 3);
    }

    public function test_the_kits_are_in_this_repository(): void
    {
        $files = [
            'starter-kits/README.md',
            'starter-kits/frontend.md',
            'starter-kits/laravel/README.md',
            'starter-kits/laravel/config/sso.php',
            'starter-kits/laravel/app/Sso/SsoClient.php',
            'starter-kits/laravel/app/Sso/SsoController.php',
            'starter-kits/laravel/app/Sso/SsoServiceProvider.php',
            'starter-kits/laravel/app/Sso/EndSignedOutSsoSession.php',
            'starter-kits/express/README.md',
            'starter-kits/express/server.js',
            'starter-kits/express/sso.js',
            'starter-kits/express/package.json',
            'starter-kits/express/.env.example',
        ];

        foreach ($files as $file) {
            $this->assertFileExists($this->root().'/'.$file);
        }

        $this->assertNotEmpty(glob($this->root().'/starter-kits/laravel/database/migrations/*.php'));
    }

    public function test_nothing_points_at_the_old_server(): void
    {
        $paths = [$this->root().'/README.md'];
        $kits = $this->root().'/starter-kits';

        if (is_dir($kits)) {
            $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($kits, RecursiveDirectoryIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                $path = str_replace(chr(92), '/',$file->getPathname());
                if ($file->isFile() && ! str_contains($path, '/node_modules/')) {
                    $paths[] = $path;
                }
            }
        }

        foreach ($paths as $path) {
            $text = strtolower((string) file_get_contents($path));
            $this->assertStringNotContainsString('single-sign-on-1', $text, "$path mentions the old server");
            if (str_contains($path, '/starter-kits/')) {
                foreach (['8080', 'mvnw', 'swagger', 'spring'] as $needle) {
                    $this->assertStringNotContainsString($needle, $text, "$path mentions $needle");
                }
            }
        }
    }

    public function test_the_kits_default_to_this_server(): void
    {
        $this->assertStringContainsString('http://localhost:8000', (string) file_get_contents($this->root().'/starter-kits/laravel/config/sso.php'));
        $this->assertStringContainsString('http://localhost:8000', (string) file_get_contents($this->root().'/starter-kits/express/.env.example'));
    }

    public function test_kit_code_is_not_shipped_with_dependencies_or_secrets(): void
    {
        $inside = shell_exec('git -C '.escapeshellarg($this->root()).' rev-parse --is-inside-work-tree 2>&1');
        if (trim((string) $inside) !== 'true') {
            $this->markTestSkipped('git is unavailable or this is not a git checkout.');
        }

        $ignore = (string) file_get_contents($this->root().'/starter-kits/express/.gitignore');
        foreach (['.env', 'node_modules'] as $entry) {
            $this->assertMatchesRegularExpression('#^/?'.preg_quote($entry, '#').'/?\s*$#m', $ignore, "$entry is not git-ignored");
        }

        foreach (['starter-kits/express/node_modules', 'starter-kits/express/.env'] as $path) {
            $out = shell_exec('git -C '.escapeshellarg($this->root()).' ls-files -- '.escapeshellarg($path));
            $this->assertSame('', trim((string) $out), "$path is tracked");
        }
    }
}
