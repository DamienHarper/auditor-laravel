<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Configuration;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\User;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * Changes made through Eloquent in a Laravel application are written to the audit tables, in the current format.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
final class AuditingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->createPostTable();
        $this->artisan('audit:schema:update')->assertExitCode(0);
    }

    protected function tearDown(): void
    {
        DB::connection('testing')->getSchemaBuilder()->dropIfExists('posts_audit');
        $this->dropPostTable();
        parent::tearDown();
    }

    public function testInsertUpdateAndDeleteAreAudited(): void
    {
        $post = Post::create(['title' => 'First', 'body' => 'Body']);
        $post->update(['title' => 'Second']);
        $post->delete();

        $entries = $this->entries();

        $this->assertSame(['remove', 'update', 'insert'], array_map(static fn (Entry $entry): string => $entry->type, $entries));
        $this->assertSame('First', $entries[1]->getDiffs()['title']['old']);
        $this->assertSame('Second', $entries[1]->getDiffs()['title']['new']);

        foreach ($entries as $entry) {
            $this->assertSame(2, $entry->schemaVersion);
            $this->assertSame((string) $post->getKey(), $entry->objectId);
        }
    }

    public function testChangesOfATransactionShareTheirTransactionId(): void
    {
        DB::connection('testing')->transaction(static function (): void {
            Post::create(['title' => 'First']);
            Post::create(['title' => 'Second']);
        });

        $entries = $this->entries();

        $this->assertCount(2, $entries);
        $this->assertNotNull($entries[0]->transactionId);
        $this->assertSame($entries[0]->transactionId, $entries[1]->transactionId);
    }

    public function testTheAuthenticatedUserIsBlamed(): void
    {
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);

        Post::create(['title' => 'First']);

        $entry = $this->entries()[0];

        $this->assertSame('42', $entry->userId);
        $this->assertSame('jane@example.com', $entry->username);
        $this->assertSame(User::class, $entry->userFqdn);
    }

    #[DefineEnvironment('resolveAnImpersonator')]
    public function testTheImpersonatorIsBlamed(): void
    {
        $user = new User(['email' => 'jane@example.com']);
        $user->id = 42;
        $this->actingAs($user);

        Post::create(['title' => 'First']);

        $this->assertSame(['id' => '1', 'username' => 'admin@example.com', 'fqdn' => User::class], $this->entries()[0]->impersonator);
    }

    public function testNothingIsAuditedWhenAuditingIsDisabled(): void
    {
        $this->app->make(Configuration::class)->disable();

        Post::create(['title' => 'First']);

        $this->assertSame([], $this->entries());
    }

    protected function resolveAnImpersonator(Application $app): void
    {
        $app['config']->set('auditor.impersonator_resolver', static function (): User {
            $impersonator = new User(['email' => 'admin@example.com']);
            $impersonator->id = 1;

            return $impersonator;
        });
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.entities', [Post::class => ['enabled' => true]]);
    }

    /**
     * @return list<Entry>
     */
    private function entries(): array
    {
        return array_values($this->app->make(Reader::class)->createQuery(Post::class)->execute());
    }
}
