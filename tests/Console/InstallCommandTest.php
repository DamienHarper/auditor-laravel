<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\AuditorLaravel\Console\InstallCommand;
use DH\AuditorLaravel\Tests\TestCase;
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
