<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * The "integrity" options of config/auditor.php, and the "integrity" option of a model.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
final class IntegrityOptionsTest extends TestCase
{
    private const string SECRET_KEY = 'c2VjcmV0';

    public function testIntegrityIsOffByDefault(): void
    {
        $configuration = $this->app->make(Configuration::class);

        $this->assertFalse($configuration->isIntegrityEnabled(Post::class));
        $this->assertNull($configuration->getCheckpointSigner());
        $this->assertSame([], $this->sealEvents());
    }

    #[DefineEnvironment('chainAndSeal')]
    public function testTheOptionsArePassedToTheProvider(): void
    {
        $configuration = $this->app->make(Configuration::class);

        $this->assertTrue($configuration->isIntegrityEnabled(Post::class));
        $this->assertInstanceOf(CheckpointSigner::class, $configuration->getCheckpointSigner());
    }

    #[DefineEnvironment('chainAndSeal')]
    public function testTheSealsAreScheduled(): void
    {
        $events = $this->sealEvents();

        $this->assertCount(1, $events);
        $this->assertSame('*/10 * * * *', $events[0]->expression);
        $this->assertStringEndsWith("'artisan' audit:checkpoint --isolated", (string) $events[0]->command);
    }

    /**
     * Environment values: booleans as strings, an empty string for "nothing", keys separated by commas.
     *
     * @param array<string, mixed> $expected
     */
    #[TestWith([null, ['enabled' => false, 'signing_key' => null, 'verify_keys' => [], 'schedule' => null]])]
    #[TestWith([true, ['enabled' => true, 'signing_key' => null, 'verify_keys' => [], 'schedule' => null]])]
    #[TestWith(['false', ['enabled' => false, 'signing_key' => null, 'verify_keys' => [], 'schedule' => null]])]
    #[TestWith([['enabled' => '1', 'signing_key' => '', 'verify_keys' => '', 'checkpoint' => ['schedule' => '']], ['enabled' => true, 'signing_key' => null, 'verify_keys' => [], 'schedule' => null]])]
    #[TestWith([['enabled' => 'true', 'signing_key' => 'k', 'verify_keys' => 'a, b,', 'checkpoint' => ['schedule' => '@hourly']], ['enabled' => true, 'signing_key' => 'k', 'verify_keys' => ['a', 'b'], 'schedule' => '@hourly']])]
    #[TestWith([['verify_keys' => ['a']], ['enabled' => false, 'signing_key' => null, 'verify_keys' => ['a'], 'schedule' => null]])]
    public function testTheOptionsAreNormalized(mixed $integrity, array $expected): void
    {
        $this->assertSame($expected, AuditorServiceProvider::integrityOptions($integrity));
    }

    #[TestWith(['maybe', 'The "auditor.integrity" option must be a boolean or an array with the "enabled", "signing_key", "verify_keys" and "checkpoint" keys; "maybe" given.'])]
    #[TestWith([1, 'The "auditor.integrity" option must be a boolean or an array with the "enabled", "signing_key", "verify_keys" and "checkpoint" keys; int given.'])]
    #[TestWith([['signing' => 'k'], 'Unknown "auditor.integrity" option(s) "signing"; allowed options are "enabled", "signing_key", "verify_keys" and "checkpoint".'])]
    #[TestWith([['enabled' => 'yes please'], 'The "auditor.integrity.enabled" option must be a boolean; string given.'])]
    #[TestWith([['enabled' => []], 'The "auditor.integrity.enabled" option must be a boolean; array given.'])]
    #[TestWith([['signing_key' => 42], 'The "auditor.integrity.signing_key" option must be a base64 Ed25519 secret key (see "php artisan audit:integrity:keygen"); int given.'])]
    #[TestWith([['verify_keys' => ['a', 3]], 'The "auditor.integrity.verify_keys" option must be a list of base64 Ed25519 public keys, or a comma-separated string of them.'])]
    #[TestWith([['verify_keys' => ['old' => 'a']], 'The "auditor.integrity.verify_keys" option must be a list of base64 Ed25519 public keys, or a comma-separated string of them.'])]
    #[TestWith([['checkpoint' => '@hourly'], 'The "auditor.integrity.checkpoint" option must be an array with a "schedule" key.'])]
    #[TestWith([['checkpoint' => ['cron' => '@hourly']], 'The "auditor.integrity.checkpoint" option must be an array with a "schedule" key.'])]
    #[TestWith([['signing_key' => 'k', 'checkpoint' => ['schedule' => 'hourly']], 'The "auditor.integrity.checkpoint.schedule" option must be a cron expression, such as "*/10 * * * *" or "@hourly"; "hourly" given.'])]
    #[TestWith([['checkpoint' => ['schedule' => '@hourly']], 'The "auditor.integrity.checkpoint.schedule" option needs "auditor.integrity.signing_key": checkpoints are signed.'])]
    public function testInvalidOptionsAreRefused(mixed $integrity, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        AuditorServiceProvider::integrityOptions($integrity);
    }

    public function testAnInvalidSigningKeyIsRefusedByTheProvider(): void
    {
        $this->app->make('config')->set('auditor.integrity', ['enabled' => true, 'signing_key' => self::SECRET_KEY]);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The integrity signing key must be a base64 encoded Ed25519 secret key');

        $this->app->make(Configuration::class);
    }

    #[TestWith([true, true])]
    #[TestWith([false, false])]
    #[TestWith([null, false])]
    public function testAModelCanBeChainedAlone(?bool $integrity, bool $chained): void
    {
        $this->app->make('config')->set('auditor.entities', [Post::class => ['integrity' => $integrity]]);
        $this->app->forgetInstance(Configuration::class);

        $this->assertSame($chained, $this->app->make(Configuration::class)->isIntegrityEnabled(Post::class));
    }

    public function testTheIntegrityOptionOfAModelIsChecked(): void
    {
        $this->app->make('config')->set('auditor.entities', [Post::class => ['integrity' => 'yes']]);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "integrity" option of model "%s" must be a boolean or null.', Post::class));

        $this->app->make(Configuration::class);
    }

    protected function chainAndSeal(Application $app): void
    {
        $app['config']->set('auditor.integrity', [
            'enabled' => true,
            'signing_key' => KeyPair::generate()->secretKey,
            'checkpoint' => ['schedule' => '*/10 * * * *'],
        ]);
    }

    /**
     * @return list<Event>
     */
    private function sealEvents(): array
    {
        return array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'audit:checkpoint'),
        ));
    }
}
