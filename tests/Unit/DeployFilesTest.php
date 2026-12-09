<?php

declare(strict_types=1);

namespace Gfh\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Batch DEPLOY-1: static checks of the Docker, Apache, PHP, Fly.io and deployment guide files.
 * These tests read the files only. They cannot start Docker or Fly, so a real deployment is still the real test.
 */
final class DeployFilesTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = dirname(__DIR__, 2);
    }

    private function readFile(string $relative): string
    {
        $path = $this->root . '/' . ltrim($relative, '/');
        $this->assertFileExists($path, 'Expected deployment file is missing: ' . $relative);
        $contents = file_get_contents($path);
        $this->assertIsString($contents, 'Could not read deployment file: ' . $relative);

        return $contents;
    }

    public function testDockerfileUsesPhp83ApacheExtensionsModulesAndDocumentFiles(): void
    {
        $dockerfile = $this->readFile('Dockerfile');

        $this->assertMatchesRegularExpression('/^FROM\s+php:8\.3-apache\b/m', $dockerfile);
        $this->assertStringContainsString('docker/apache-gfh.conf', $dockerfile);
        $this->assertStringContainsString('docker/php.ini', $dockerfile);
        $this->assertStringContainsString('docker/entrypoint.sh', $dockerfile);
        $this->assertStringContainsString('php bin/publish-assets.php', $dockerfile);

        foreach (['rewrite', 'headers', 'expires', 'remoteip'] as $module) {
            $this->assertMatchesRegularExpression(
                '/a2enmod[^\n]*\b' . preg_quote($module, '/') . '\b/',
                $dockerfile,
                'Dockerfile must enable Apache module: ' . $module,
            );
        }

        foreach (['pdo_pgsql', 'sodium', 'gd', 'mbstring', 'fileinfo', 'opcache'] as $extension) {
            $this->assertStringContainsString($extension, $dockerfile, 'Dockerfile must install or check extension: ' . $extension);
        }

        $this->assertStringContainsString('--with-jpeg', $dockerfile);
        $this->assertStringContainsString('--with-webp', $dockerfile);
        $this->assertStringContainsString("sed -i 's/\\r$//'", $dockerfile, 'Dockerfile must strip Windows line endings from the copied configs');
    }

    public function testDockerignoreExcludesSecretsAndTestsButKeepsRuntimeCode(): void
    {
        $ignore = $this->readFile('.dockerignore');
        $lines = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $ignore) ?: []),
            static fn (string $line): bool => $line !== '' && !str_starts_with($line, '#'),
        ));

        $this->assertContains('.env', $lines);
        $this->assertContains('tests', $lines);
        $this->assertContains('.git', $lines);
        $this->assertContains('!.env.example', $lines);

        foreach (['database', 'database/', 'bin', 'bin/', 'core', 'core/', 'public', 'public/', 'orgs', 'orgs/', 'templates', 'templates/', 'extensions', 'extensions/'] as $mustKeep) {
            $this->assertNotContains($mustKeep, $lines, '.dockerignore must not exclude ' . $mustKeep);
        }
    }

    public function testFlyTomlHasRegionHealthMountAndMachineSettings(): void
    {
        $fly = $this->readFile('fly.toml');

        $this->assertMatchesRegularExpression('/^\s*primary_region\s*=\s*[\'"](sin|nrt)[\'"]/m', $fly);
        $this->assertMatchesRegularExpression('/^\s*force_https\s*=\s*true\b/m', $fly);
        $this->assertMatchesRegularExpression('/^\s*min_machines_running\s*=\s*1\b/m', $fly);
        $this->assertMatchesRegularExpression('/^\s*auto_stop_machines\s*=\s*[\'"]off[\'"]/m', $fly);
        $this->assertMatchesRegularExpression('/^\s*destination\s*=\s*[\'"]\/var\/www\/html\/storage[\'"]/m', $fly);
        $this->assertMatchesRegularExpression('/^\s*path\s*=\s*[\'"]\/health[\'"]/m', $fly);
        $this->assertMatchesRegularExpression('/^\s*internal_port\s*=\s*80\b/m', $fly);
        $this->assertMatchesRegularExpression('/^\s*memory\s*=\s*[\'"]512mb[\'"]/m', $fly);
    }

    public function testApacheConfSetsHttpsFontCacheSecurityHeadersAndDeniesDotfiles(): void
    {
        $conf = $this->readFile('docker/apache-gfh.conf');

        $this->assertMatchesRegularExpression('/DocumentRoot\s+\/var\/www\/html\/public\b/', $conf);
        $this->assertMatchesRegularExpression('/SetEnvIf(?:NoCase)?\s+X-Forwarded-Proto\s+"[^"]*https[^"]*"\s+HTTPS=on/', $conf);
        $this->assertStringContainsString('RemoteIPHeader Fly-Client-IP', $conf);
        $this->assertStringContainsString('X-Content-Type-Options "nosniff"', $conf);
        $this->assertStringContainsString('Referrer-Policy "strict-origin-when-cross-origin"', $conf);
        $this->assertStringContainsString('Strict-Transport-Security', $conf);
        $this->assertStringContainsString('public, max-age=31536000, immutable', $conf);
        $this->assertStringContainsString('/assets/fonts/', $conf);
        $this->assertMatchesRegularExpression('/<FilesMatch\s+"\^\\\\\.">.*?Require all denied.*?<\/FilesMatch>/s', $conf);
        $this->assertStringContainsString('MaxRequestWorkers', $conf);
    }

    public function testApacheConfNeverOverridesTheApplicationsOwnCacheHeaders(): void
    {
        $conf = $this->readFile('docker/apache-gfh.conf');

        // PHP sets Cache-Control itself (no-store by default, caching for product photos and branding.css).
        $this->assertStringNotContainsString('Cache-Control "no-store"', $conf);
        $this->assertDoesNotMatchRegularExpression('/FilesMatch\s+"[^"]*php[^"]*"/i', $conf);
        $this->assertDoesNotMatchRegularExpression('/LocationMatch\s+"[^"]*api[^"]*"/i', $conf);
    }

    public function testPhpIniHasProductionSettingsAndMatchesTheImageLimit(): void
    {
        $ini = $this->readFile('docker/php.ini');

        $this->assertMatchesRegularExpression('/^expose_php\s*=\s*Off\b/m', $ini);
        $this->assertMatchesRegularExpression('/^display_errors\s*=\s*Off\b/m', $ini);
        $this->assertMatchesRegularExpression('/^log_errors\s*=\s*On\b/m', $ini);
        $this->assertMatchesRegularExpression('/^opcache\.enable\s*=\s*1\b/m', $ini);
        $this->assertMatchesRegularExpression('/^\s*memory_limit\s*=\s*256M\b/m', $ini);
        $this->assertMatchesRegularExpression('/^upload_max_filesize\s*=\s*5M\b/m', $ini);
        $this->assertMatchesRegularExpression('/^date\.timezone\s*=\s*Asia\/Manila\b/m', $ini);
        $this->assertDoesNotMatchRegularExpression('/^error_log\s*=/m', $ini, 'PHP errors must go to Apache\'s error log, not a file Apache\'s user cannot open');
    }

    public function testEntrypointCreatesStorageFoldersStartsApacheAndUsesLfOnly(): void
    {
        $script = $this->readFile('docker/entrypoint.sh');

        $this->assertStringNotContainsString("\r", $script, 'docker/entrypoint.sh must use LF line endings only');
        $this->assertStringContainsString('/var/www/html/storage/logs', $script);
        $this->assertStringContainsString('/var/www/html/storage/sessions', $script);
        $this->assertStringContainsString('/var/www/html/storage/uploads', $script);
        $this->assertStringContainsString('www-data', $script);
        $this->assertMatchesRegularExpression('/exec\s+apache2-foreground\s*$/', trim($script));
    }

    public function testDeployGuideMentionsEveryEnvExampleSettingAndOnlyExistingBinScripts(): void
    {
        $envExample = $this->readFile('.env.example');
        $guide = $this->readFile('docs/deploy.md');

        preg_match_all('/^([A-Z][A-Z0-9_]+)=/m', $envExample, $envMatches);
        $this->assertNotEmpty($envMatches[1], 'Expected settings in .env.example');

        foreach (array_unique($envMatches[1]) as $name) {
            $this->assertStringContainsString($name, $guide, 'docs/deploy.md must mention the .env.example setting: ' . $name);
        }

        $this->assertStringContainsString('MIGRATOR_URL_', $guide);

        preg_match_all('/\bphp\s+bin\/([a-z0-9_-]+\.php)\b/i', $guide, $binMatches);
        $this->assertNotEmpty($binMatches[1], 'Expected bin/ commands in docs/deploy.md');

        foreach (array_unique($binMatches[1]) as $script) {
            $this->assertFileExists($this->root . '/bin/' . $script, 'docs/deploy.md names a script that does not exist: bin/' . $script);
        }

        $this->assertStringNotContainsString('pwsh -Command', $guide, 'The install command must run in the PowerShell the owner already has');
    }

    /** @return array<string, array{string}> */
    public static function batchFiles(): array
    {
        return [
            'Dockerfile' => ['Dockerfile'],
            '.dockerignore' => ['.dockerignore'],
            '.gitattributes' => ['.gitattributes'],
            'docker/apache-gfh.conf' => ['docker/apache-gfh.conf'],
            'docker/php.ini' => ['docker/php.ini'],
            'docker/entrypoint.sh' => ['docker/entrypoint.sh'],
            'fly.toml' => ['fly.toml'],
            'docs/deploy.md' => ['docs/deploy.md'],
        ];
    }

    #[DataProvider('batchFiles')]
    public function testNoBatchFileContainsRealLookingSecretsOrCredentialedDatabaseUrls(string $relativePath): void
    {
        $contents = $this->readFile($relativePath);

        $this->assertDoesNotMatchRegularExpression(
            '/base64:[A-Za-z0-9+\/]{40,}={0,2}/',
            $contents,
            $relativePath . ' must not contain a real-looking APP_KEY',
        );

        preg_match_all('/postgresql:\/\/[^\s"\'`<>]+/i', $contents, $urlMatches);
        foreach ($urlMatches[0] as $url) {
            $isPlaceholder = str_contains($url, 'REPLACE_') || str_contains($url, 'YOUR_') || str_contains($url, 'change-me');
            $this->assertTrue($isPlaceholder, $relativePath . ' contains a postgresql:// address without a clear placeholder: ' . $url);
        }
    }
}
