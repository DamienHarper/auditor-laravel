<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Event\CheckpointCreatedEvent;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Exception\TimestampException;
use DH\Auditor\Integrity\Anchor\NdjsonCheckpointLog;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\CheckpointSigner;
use DH\Auditor\Integrity\KeyPair;
use DH\Auditor\Integrity\Timestamp\Rfc3161TimestampAuthority;
use DH\Auditor\Integrity\Timestamp\TimestampVerifier;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Integrity\LazyTimestampAuthority;
use DH\AuditorLaravel\Tests\Fixtures\Integrity\FakeTimestampAuthority;
use DH\AuditorLaravel\Tests\Fixtures\Integrity\MemoryCheckpointPublisher;
use DH\AuditorLaravel\Tests\Fixtures\Integrity\UnboundCheckpointPublisher;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Console\Scheduling\Event;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Event as Events;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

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
    #[TestWith([null, ['enabled' => false, 'signing_key' => null, 'verify_keys' => [], 'schedule' => null, 'timestamp' => ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []], 'anchor' => ['path' => null, 'publishers' => []], 'verify' => ['schedule' => null, 'from_last_seal' => false, 'record' => true]]])]
    #[TestWith([true, ['enabled' => true, 'signing_key' => null, 'verify_keys' => [], 'schedule' => null, 'timestamp' => ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []], 'anchor' => ['path' => null, 'publishers' => []], 'verify' => ['schedule' => null, 'from_last_seal' => false, 'record' => true]]])]
    #[TestWith(['false', ['enabled' => false, 'signing_key' => null, 'verify_keys' => [], 'schedule' => null, 'timestamp' => ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []], 'anchor' => ['path' => null, 'publishers' => []], 'verify' => ['schedule' => null, 'from_last_seal' => false, 'record' => true]]])]
    #[TestWith([['enabled' => '1', 'signing_key' => '', 'verify_keys' => '', 'checkpoint' => ['schedule' => ''], 'verify' => ['record' => '']], ['enabled' => true, 'signing_key' => null, 'verify_keys' => [], 'schedule' => null, 'timestamp' => ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []], 'anchor' => ['path' => null, 'publishers' => []], 'verify' => ['schedule' => null, 'from_last_seal' => false, 'record' => true]]])]
    #[TestWith([['enabled' => 'true', 'signing_key' => 'k', 'verify_keys' => 'a, b,', 'checkpoint' => ['schedule' => '@hourly']], ['enabled' => true, 'signing_key' => 'k', 'verify_keys' => ['a', 'b'], 'schedule' => '@hourly', 'timestamp' => ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []], 'anchor' => ['path' => null, 'publishers' => []], 'verify' => ['schedule' => null, 'from_last_seal' => false, 'record' => true]]])]
    #[TestWith([['verify_keys' => ['a']], ['enabled' => false, 'signing_key' => null, 'verify_keys' => ['a'], 'schedule' => null, 'timestamp' => ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []], 'anchor' => ['path' => null, 'publishers' => []], 'verify' => ['schedule' => null, 'from_last_seal' => false, 'record' => true]]])]
    #[TestWith([['verify_keys' => ['a'], 'verify' => ['schedule' => '@daily', 'record' => false]], ['enabled' => false, 'signing_key' => null, 'verify_keys' => ['a'], 'schedule' => null, 'timestamp' => ['authorities' => [], 'trusted_certificates' => [], 'untrusted_certificates' => []], 'anchor' => ['path' => null, 'publishers' => []], 'verify' => ['schedule' => '@daily', 'from_last_seal' => false, 'record' => false]]])]
    public function testTheOptionsAreNormalized(mixed $integrity, array $expected): void
    {
        $this->assertSame($expected, AuditorServiceProvider::integrityOptions($integrity));
    }

    public function testThePhaseTwoOptionsAreNormalized(): void
    {
        $options = AuditorServiceProvider::integrityOptions([
            'timestamp' => [
                'authorities' => 'https://a.example.com/tsr, https://b.example.com/tsr',
                'trusted_certificates' => '/tsa/a.pem,/tsa/b.pem',
                'untrusted_certificates' => ['config/tsa/intermediate.pem', 'C:\tsa\intermediate.pem'],
            ],
            'anchor' => ['path' => '', 'publishers' => [MemoryCheckpointPublisher::class]],
            'verify' => ['schedule' => '@daily', 'from_last_seal' => 'true'],
        ]);

        $this->assertSame([
            'authorities' => [
                ['url' => 'https://a.example.com/tsr', 'policy' => null, 'name' => null, 'class' => null],
                ['url' => 'https://b.example.com/tsr', 'policy' => null, 'name' => null, 'class' => null],
            ],
            'trusted_certificates' => ['/tsa/a.pem', '/tsa/b.pem'],
            // relative to the base path of the application
            'untrusted_certificates' => [$this->app->basePath('config/tsa/intermediate.pem'), 'C:\tsa\intermediate.pem'],
        ], $options['timestamp']);
        $this->assertSame(['path' => null, 'publishers' => [MemoryCheckpointPublisher::class]], $options['anchor']);
        $this->assertSame(['schedule' => '@daily', 'from_last_seal' => true, 'record' => true], $options['verify']);

        // empty values of the environment: the defaults (an option on by default stays on)
        $options = AuditorServiceProvider::integrityOptions(['verify' => ['schedule' => '', 'from_last_seal' => '', 'record' => '']]);
        $this->assertSame(['schedule' => null, 'from_last_seal' => false, 'record' => true], $options['verify']);

        $options = AuditorServiceProvider::integrityOptions(['verify' => ['record' => 'false']]);
        $this->assertFalse($options['verify']['record']);
        $options = AuditorServiceProvider::integrityOptions(['verify' => ['record' => null]]);
        $this->assertTrue($options['verify']['record']);
    }

    public function testAWebHostWithTheVerifyKeysAloneKeepsTheVerifySchedule(): void
    {
        // it does not run the schedule, but tells from it whether a run is missing
        $this->assertSame('@daily', AuditorServiceProvider::integrityOptions(['verify_keys' => 'k', 'verify' => ['schedule' => '@daily']])['verify']['schedule']);
    }

    #[TestWith(['/mnt/worm/checkpoints.ndjson', '/mnt/worm/checkpoints.ndjson'])]
    #[TestWith(['C:\audit\checkpoints.ndjson', 'C:\audit\checkpoints.ndjson'])]
    #[TestWith(['c:/audit/checkpoints.ndjson', 'c:/audit/checkpoints.ndjson'])]
    #[TestWith(['\\\server\share\checkpoints.ndjson', '\\\server\share\checkpoints.ndjson'])]
    #[TestWith(['s3://bucket/checkpoints.ndjson', 's3://bucket/checkpoints.ndjson'])]
    #[TestWith(['storage/checkpoints.ndjson', null])]
    #[TestWith(['./var/c:/checkpoints.ndjson', null])]
    public function testARelativeAnchorPathIsResolvedAgainstTheBasePath(string $path, ?string $resolved): void
    {
        $this->assertSame($resolved ?? $this->app->basePath($path), AuditorServiceProvider::integrityOptions(['anchor' => ['path' => $path]])['anchor']['path']);
    }

    public function testTheAnchoredCopyIsWrittenBeforeTheListenersOfTheApplication(): void
    {
        // created empty, as when the copy is set up
        $path = tempnam(sys_get_temp_dir(), 'anchor');
        $this->assertIsString($path);
        config()->set('auditor.integrity.anchor.path', $path);
        Events::listen(static function (CheckpointCreatedEvent $event): never {
            throw new \RuntimeException('Unreachable chat.');
        });
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, new \DateTimeImmutable(), id: 1);

        try {
            $this->app->make(EventDispatcher::class)->dispatch(new CheckpointCreatedEvent($checkpoint));
            $this->fail('The listener of the application did not run.');
        } catch (\RuntimeException $exception) {
            $this->assertSame('Unreachable chat.', $exception->getMessage());
            $this->assertCount(1, new NdjsonCheckpointLog($path)->read());
        } finally {
            @unlink($path);
        }
    }

    public function testACopyThatFailsDoesNotSkipTheListenersOfTheApplication(): void
    {
        // created empty, as when the copy is set up
        $path = tempnam(sys_get_temp_dir(), 'anchor');
        $this->assertIsString($path);
        config()->set('auditor.integrity.anchor', ['path' => $path, 'publishers' => [UnboundCheckpointPublisher::class, MemoryCheckpointPublisher::class]]);
        $heard = [];
        Events::listen(static function (CheckpointCreatedEvent $event) use (&$heard): void {
            $heard[] = $event->checkpoint->id;
        });
        $checkpoint = new Checkpoint('post_audit', CheckpointKind::Seal, 1, str_repeat('a', 64), null, new \DateTimeImmutable(), id: 1);

        try {
            $this->app->make(EventDispatcher::class)->dispatch(new CheckpointCreatedEvent($checkpoint));
            $this->fail('The failure of the copy should be thrown.');
        } catch (BindingResolutionException $bindingResolutionException) {
            $this->assertStringContainsString(UnboundCheckpointPublisher::class, $bindingResolutionException->getMessage());
            $this->assertSame([1], $heard, 'The listeners of the application ran.');
            $this->assertCount(1, new NdjsonCheckpointLog($path)->read(), 'A publisher that cannot be built fails alone.');
        }

        // a listener of the application that fails too: both are told, the copy first
        Events::listen(static function (CheckpointCreatedEvent $event): never {
            throw new \RuntimeException('Unreachable chat.');
        });

        try {
            $this->app->make(EventDispatcher::class)->dispatch(new CheckpointCreatedEvent($checkpoint));
            $this->fail('The failures should be thrown.');
        } catch (\RuntimeException $runtimeException) {
            $this->assertStringContainsString(UnboundCheckpointPublisher::class, $runtimeException->getMessage());
            $this->assertStringEndsWith(' A listener of CheckpointCreatedEvent failed too: Unreachable chat.', $runtimeException->getMessage());
            $this->assertInstanceOf(BindingResolutionException::class, $runtimeException->getPrevious());
            $this->assertSame([1, 1], $heard);
        } finally {
            @unlink($path);
        }
    }

    #[DefineEnvironment('timestampByUrlAndClass')]
    public function testTheTimestampAuthoritiesAreBuilt(): void
    {
        $configuration = $this->app->make(Configuration::class);
        $authorities = $configuration->getTimestampAuthorities();

        $this->assertCount(2, $authorities);
        // built at their first use: the provider is built on every request
        $this->assertContainsOnlyInstancesOf(LazyTimestampAuthority::class, $authorities);
        $this->assertNull(new \ReflectionProperty(LazyTimestampAuthority::class, 'authority')->getValue($authorities[0]));
        $this->assertNull(new \ReflectionProperty(LazyTimestampAuthority::class, 'authority')->getValue($authorities[1]));
        $this->assertSame('example', $authorities[0]->getName());
        $this->assertInstanceOf(Rfc3161TimestampAuthority::class, $authorities[0]->authority());
        $this->assertSame('1.2.3.4', new \ReflectionProperty(Rfc3161TimestampAuthority::class, 'policy')->getValue($authorities[0]->authority()));
        $this->assertInstanceOf(FakeTimestampAuthority::class, $authorities[1]->authority());
        $verifier = $configuration->getTimestampVerifier();
        $this->assertInstanceOf(TimestampVerifier::class, $verifier);
        $this->assertTrue($verifier->canVerifyAuthorities());
        $this->assertSame(['/tsa/intermediate.pem'], new \ReflectionProperty(TimestampVerifier::class, 'untrustedCertificates')->getValue($verifier));
    }

    #[DefineEnvironment('timestampByUrlAndClass')]
    #[DefineEnvironment('bindAnHttpClient')]
    public function testTheAuthoritiesByUrlUseTheBoundHttpClient(): void
    {
        $authorities = $this->app->make(Configuration::class)->getTimestampAuthorities();
        $this->assertInstanceOf(LazyTimestampAuthority::class, $authorities[0]);

        $this->assertSame($this->app->make(ClientInterface::class), new \ReflectionProperty(Rfc3161TimestampAuthority::class, 'client')->getValue($authorities[0]->authority()));
    }

    #[DefineEnvironment('timestampByUrlAndClass')]
    public function testTheAuthoritiesByUrlUseGuzzleWithTimeoutsWithoutBoundHttpClient(): void
    {
        $authorities = $this->app->make(Configuration::class)->getTimestampAuthorities();
        $this->assertInstanceOf(LazyTimestampAuthority::class, $authorities[0]);

        $client = new \ReflectionProperty(Rfc3161TimestampAuthority::class, 'client')->getValue($authorities[0]->authority());
        $this->assertInstanceOf(GuzzleClient::class, $client);
        $config = new \ReflectionProperty(GuzzleClient::class, 'config')->getValue($client);
        $this->assertIsArray($config);
        $this->assertSame([10, 30], [$config['connect_timeout'] ?? null, $config['timeout'] ?? null]);
    }

    #[DefineEnvironment('timestampByUrlAndClass')]
    public function testAnAuthorityThatTheContainerDoesNotBuildIsRefusedAtItsUse(): void
    {
        $this->app->bind(FakeTimestampAuthority::class, static fn (): MemoryCheckpointPublisher => new MemoryCheckpointPublisher());
        $authorities = $this->app->make(Configuration::class)->getTimestampAuthorities();
        $this->assertInstanceOf(LazyTimestampAuthority::class, $authorities[1]);

        try {
            $authorities[1]->getName();
            $this->fail('An authority that cannot be built fails as an authority.');
        } catch (TimestampException $timestampException) {
            $this->assertStringStartsWith(\sprintf('The timestamp authority "%s" could not be built: The timestamp authority "%s" of "auditor.integrity.timestamp.authorities" must implement', FakeTimestampAuthority::class, FakeTimestampAuthority::class), $timestampException->getMessage());
            $this->assertInstanceOf(\InvalidArgumentException::class, $timestampException->getPrevious());
        }
    }

    public function testAClassThatIsNotAnAuthorityIsRefused(): void
    {
        $this->app->make('config')->set('auditor.integrity.timestamp.authorities', [['class' => MemoryCheckpointPublisher::class]]);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The timestamp authority "%s" of "auditor.integrity.timestamp.authorities" must implement', MemoryCheckpointPublisher::class));

        $this->app->make(Configuration::class);
    }

    #[DefineEnvironment('verifyAgainstTheAnchor')]
    public function testTheVerificationsAreScheduled(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'audit:verify'),
        ));

        $this->assertCount(1, $events);
        $this->assertSame('0 3 * * *', $events[0]->expression);
        $this->assertStringEndsWith("'artisan' audit:verify --dispatch-events --from-last-seal --anchor='/mnt/worm/checkpoints.ndjson'", (string) $events[0]->command);
    }

    #[DefineEnvironment('verifyWithoutRecord')]
    public function testTheScheduledVerificationsMayRecordNothing(): void
    {
        $events = array_values(array_filter(
            $this->app->make(Schedule::class)->events(),
            static fn (Event $event): bool => str_contains((string) $event->command, 'audit:verify'),
        ));

        $this->assertCount(1, $events);
        $this->assertStringEndsWith("'artisan' audit:verify --dispatch-events --no-record", (string) $events[0]->command);
    }

    #[TestWith([['timestamp' => 'https://tsa'], 'The "auditor.integrity.timestamp" option must be an array with the "authorities", "trusted_certificates" and "untrusted_certificates" keys.'])]
    #[TestWith([['timestamp' => ['authorities' => [42]]], 'The "auditor.integrity.timestamp.authorities" option must be a list of URLs, of "{url, policy, name}" or of "{class}" (or a comma-separated string of URLs).'])]
    #[TestWith([['timestamp' => ['authorities' => [['policy' => '1.2']]]], 'A timestamp authority of "auditor.integrity.timestamp.authorities" needs a "url" or a "class".'])]
    #[TestWith([['timestamp' => ['authorities' => [['class' => 'A', 'url' => 'https://tsa']]]], 'A timestamp authority of "auditor.integrity.timestamp.authorities" given as a "class" takes no other key: the class sets them.'])]
    #[TestWith([['timestamp' => ['authorities' => [['url' => '']]]], 'The "url" of a timestamp authority of "auditor.integrity.timestamp.authorities" must be a non-empty string.'])]
    #[TestWith([['timestamp' => ['trusted_certificates' => [3]]], 'The "auditor.integrity.timestamp.trusted_certificates" option must be a list of paths to PEM files, or a comma-separated string of them.'])]
    #[TestWith([['anchor' => '/tmp/x'], 'The "auditor.integrity.anchor" option must be an array with the "path" and "publishers" keys.'])]
    #[TestWith([['anchor' => ['path' => 3]], 'The "auditor.integrity.anchor.path" option must be the path of a file; int given.'])]
    #[TestWith([['anchor' => ['publishers' => ['stdClass']]], 'The "auditor.integrity.anchor.publishers" option must be a list of classes implementing DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface.'])]
    #[TestWith([['timestamp' => ['authority' => 'https://tsa']], 'The "auditor.integrity.timestamp" option must be an array with the "authorities", "trusted_certificates" and "untrusted_certificates" keys.'])]
    #[TestWith([['timestamp' => ['authorities' => ['main' => 'https://tsa']]], 'The "auditor.integrity.timestamp.authorities" option must be a list of URLs, of "{url, policy, name}" or of "{class}" (or a comma-separated string of URLs).'])]
    #[TestWith([['timestamp' => ['authorities' => [['url' => 'https://tsa', 'timeout' => 3]]]], 'The "auditor.integrity.timestamp.authorities" option must be a list of URLs, of "{url, policy, name}" or of "{class}" (or a comma-separated string of URLs).'])]
    #[TestWith([['timestamp' => ['authorities' => [['url' => 3]]]], 'The "url" of a timestamp authority of "auditor.integrity.timestamp.authorities" must be a non-empty string.'])]
    #[TestWith([['timestamp' => ['authorities' => [['class' => 'A', 'policy' => '1.2']]]], 'A timestamp authority of "auditor.integrity.timestamp.authorities" given as a "class" takes no other key: the class sets them.'])]
    #[TestWith([['timestamp' => ['authorities' => [['class' => 'A', 'name' => 'a']]]], 'A timestamp authority of "auditor.integrity.timestamp.authorities" given as a "class" takes no other key: the class sets them.'])]
    #[TestWith([['anchor' => ['file' => '/tmp/x']], 'The "auditor.integrity.anchor" option must be an array with the "path" and "publishers" keys.'])]
    #[TestWith([['anchor' => ['publishers' => ['main' => MemoryCheckpointPublisher::class]]], 'The "auditor.integrity.anchor.publishers" option must be a list of classes implementing DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface.'])]
    #[TestWith([['verify' => ['cron' => '@daily']], 'The "auditor.integrity.verify" option must be an array with the "schedule", "from_last_seal" and "record" keys.'])]
    #[TestWith([['verify' => ['schedule' => 3]], 'The "auditor.integrity.verify.schedule" option must be a cron expression, such as "0 3 * * *" or "@daily"; int given.'])]
    #[TestWith([['verify' => ['from_last_seal' => 1.0]], 'The "auditor.integrity.verify.from_last_seal" option must be a boolean; float given.'])]
    #[TestWith([['verify' => '@daily'], 'The "auditor.integrity.verify" option must be an array with the "schedule", "from_last_seal" and "record" keys.'])]
    #[TestWith([['verify' => ['schedule' => 'nightly']], 'The "auditor.integrity.verify.schedule" option must be a cron expression, such as "0 3 * * *" or "@daily"; "nightly" given.'])]
    #[TestWith([['verify' => ['record' => 'maybe']], 'The "auditor.integrity.verify.record" option must be a boolean; "maybe" given.'])]
    #[TestWith([['verify' => ['record' => 0.0]], 'The "auditor.integrity.verify.record" option must be a boolean; float given.'])]
    #[TestWith([['verify' => ['from_last_seal' => 'maybe']], 'The "auditor.integrity.verify.from_last_seal" option must be a boolean; "maybe" given.'])]
    #[TestWith(['maybe', 'The "auditor.integrity" option must be a boolean or an array with the "enabled", "signing_key", "verify_keys", "checkpoint", "timestamp", "anchor" and "verify" keys; "maybe" given.'])]
    #[TestWith([1, 'The "auditor.integrity" option must be a boolean or an array with the "enabled", "signing_key", "verify_keys", "checkpoint", "timestamp", "anchor" and "verify" keys; int given.'])]
    #[TestWith([['signing' => 'k'], 'Unknown "auditor.integrity" option(s) "signing"; allowed options are "enabled", "signing_key", "verify_keys", "checkpoint", "timestamp", "anchor" and "verify".'])]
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

    protected function timestampByUrlAndClass(Application $app): void
    {
        $app['config']->set('auditor.integrity.timestamp', [
            'authorities' => [['url' => 'https://tsa.example.com/tsr', 'policy' => '1.2.3.4', 'name' => 'example'], ['class' => FakeTimestampAuthority::class]],
            'trusted_certificates' => ['/tsa/root.pem'],
            'untrusted_certificates' => ['/tsa/intermediate.pem'],
        ]);
    }

    protected function bindAnHttpClient(Application $app): void
    {
        $app->singleton(ClientInterface::class, static fn (): ClientInterface => new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new \LogicException('Not sent in this test.');
            }
        });
    }

    protected function verifyAgainstTheAnchor(Application $app): void
    {
        $app['config']->set('auditor.integrity.anchor.path', '/mnt/worm/checkpoints.ndjson');
        $app['config']->set('auditor.integrity.verify', ['schedule' => '0 3 * * *', 'from_last_seal' => true]);
    }

    protected function verifyWithoutRecord(Application $app): void
    {
        $app['config']->set('auditor.integrity.verify', ['schedule' => '@daily', 'record' => false]);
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
