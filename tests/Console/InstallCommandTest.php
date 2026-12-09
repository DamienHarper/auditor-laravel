<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\InstallCommand;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(InstallCommand::class)]
final class InstallCommandTest extends TestCase
{
    protected function tearDown(): void
    {
        @unlink($this->app->configPath('auditor.php'));
        $this->app->make(Filesystem::class)->deleteDirectory($this->app->publicPath('vendor/auditor'));
        parent::tearDown();
    }

    public function testPublishesTheConfiguration(): void
    {
        $this->assertFileDoesNotExist($this->app->configPath('auditor.php'));

        $this->artisan('auditor:install')
            ->expectsOutputToContain('auditor is installed.')
            ->assertExitCode(0)
        ;

        $this->assertFileEquals(__DIR__.'/../../config/auditor.php', $this->app->configPath('auditor.php'));
        foreach (['app.css', 'preflight.css', 'viewer.js'] as $asset) {
            $this->assertFileEquals(__DIR__.'/../../resources/dist/'.$asset, $this->app->publicPath('vendor/auditor/'.$asset));
        }
    }

    public function testAlwaysReplacesThePublishedAssets(): void
    {
        $this->app->make(Filesystem::class)->ensureDirectoryExists($this->app->publicPath('vendor/auditor'));
        file_put_contents($this->app->publicPath('vendor/auditor/app.css'), '/* old */');

        $this->artisan('auditor:install')->assertExitCode(0);

        $this->assertFileEquals(__DIR__.'/../../resources/dist/app.css', $this->app->publicPath('vendor/auditor/app.css'));
    }

    public function testKeepsAPublishedConfigurationUnlessForced(): void
    {
        file_put_contents($this->app->configPath('auditor.php'), '<?php return [];');

        $this->artisan('auditor:install')->assertExitCode(0);
        $this->assertStringEqualsFile($this->app->configPath('auditor.php'), '<?php return [];');

        $this->artisan('auditor:install', ['--force' => true])->assertExitCode(0);
        $this->assertFileEquals(__DIR__.'/../../config/auditor.php', $this->app->configPath('auditor.php'));
    }
}
