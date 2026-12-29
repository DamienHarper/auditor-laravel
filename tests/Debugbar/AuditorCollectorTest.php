<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Debugbar;

use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Debugbar\AuditorCollector;
use DH\AuditorLaravel\Debugbar\AuditorCollectorProvider;
use DH\AuditorLaravel\Debugbar\WriteRecorder;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Article;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Tag;
use DH\AuditorLaravel\Tests\TestCase;
use Fruitcake\LaravelDebugbar\LaravelDebugbar;
use Fruitcake\LaravelDebugbar\ServiceProvider as DebugbarServiceProvider;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * The "auditor" tab of Laravel Debugbar.
 *
 * @internal
 */
#[CoversClass(AuditorCollector::class)]
#[CoversClass(AuditorCollectorProvider::class)]
#[CoversClass(AuditorServiceProvider::class)]
final class AuditorCollectorTest extends TestCase
{
    use DiagnosticSchemaTrait;

    public function testTheTabListsTheWrites(): void
    {
        $collector = $this->collector();
        $this->createTables();
        $collector->reset();

        Article::create(['title' => 'First']);
        Tag::create(['name' => 'php']);
        DB::table('articles')->where('title', 'First')->update(['views' => 1]);

        $data = $collector->collect();
        $this->assertSame(3, $data['count']);
        $this->assertSame(['audited', 'ignored', 'warning'], array_column($data['messages'], 'label'));

        [$audited, $ignored, $missing] = $data['messages'];
        $this->assertStringStartsWith('insert '.Article::class.'#1: ', $audited['message']);
        $this->assertStringContainsString('title', $audited['message']);
        $this->assertStringStartsWith('insert '.Tag::class.'#1 is not audited: the model is not one of the audited models', $ignored['message']);
        $this->assertSame('UPDATE '.Article::class.' is not audited: a query fires no model event', $missing['message']);
        // The statement without its values
        $context = json_encode($missing, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('where', $context);
        $this->assertStringNotContainsString('First', $context);
        $this->assertStringContainsString('AuditorCollectorTest.php', $context);

        // Collecting twice does not list the writes twice; a new request starts from nothing
        $this->assertSame(3, $collector->collect()['count']);
        $collector->reset();
        $this->assertSame(0, $collector->collect()['count']);
    }

    #[DefineEnvironment('auditDirectQueries')]
    public function testTheTabTellsHowManyRowsADirectQueryChanged(): void
    {
        $collector = $this->collector();
        $this->createTables();
        $article = Article::create(['title' => 'First']);
        Article::create(['title' => 'Second']);
        $collector->reset();

        Article::query()->update(['title' => 'Query']);
        DB::table('articles')->where('id', 2)->delete();
        $article->title = 'Quiet';
        $article->saveQuietly();

        $messages = $collector->collect()['messages'];
        $this->assertSame(['audited', 'audited', 'audited'], array_column($messages, 'label'));
        $this->assertSame('UPDATE '.Article::class.': 2 rows audited (direct_queries)', $messages[0]['message']);
        $this->assertSame('DELETE '.Article::class.': 1 row audited (direct_queries)', $messages[1]['message']);
        $this->assertStringStartsWith('update '.Article::class.'#1: title', $messages[2]['message']);
    }

    public function testTheWritesBeyondTheLimitAreCounted(): void
    {
        $collector = $this->collector();
        $this->createTables();
        $collector->reset();

        for ($i = 0; $i <= WriteRecorder::LIMIT; ++$i) {
            DB::table('articles')->update(['views' => $i]);
        }

        $messages = $collector->collect()['messages'];
        $this->assertCount(WriteRecorder::LIMIT + 1, $messages);
        $this->assertSame('1 more writes are not listed.', end($messages)['message']);
    }

    public function testTheTabHasAWidget(): void
    {
        $widgets = $this->collector()->getWidgets();

        $this->assertSame('history', $widgets['auditor']['icon']);
        $this->assertArrayHasKey('auditor:badge', $widgets);
    }

    #[DefineEnvironment('turnTheTabOff')]
    public function testTheTabCanBeTurnedOff(): void
    {
        $this->assertFalse($this->debugbar()->hasCollector('auditor'));
    }

    public function testTheConfigurationOfTheApplicationWins(): void
    {
        // Testbench sets the environment once the packages are registered, an application before
        $config = $this->app->make('config');
        $config->set('debugbar.custom_collectors', ['App\OtherCollector' => true]);
        new AuditorServiceProvider($this->app)->register();
        $this->assertSame(['App\OtherCollector' => true, AuditorCollectorProvider::class => true], $config->get('debugbar.custom_collectors'));

        $config->set('debugbar.custom_collectors', [AuditorCollectorProvider::class => false]);
        new AuditorServiceProvider($this->app)->register();
        $this->assertSame([AuditorCollectorProvider::class => false], $config->get('debugbar.custom_collectors'));
    }

    protected function auditDirectQueries(mixed $app): void
    {
        $app['config']->set('auditor.direct_queries', 'audit');
    }

    protected function turnTheTabOff(mixed $app): void
    {
        $app['config']->set('debugbar.collectors.auditor', false);
    }

    #[\Override]
    protected function getPackageProviders($app): array
    {
        return [AuditorServiceProvider::class, DebugbarServiceProvider::class];
    }

    private function collector(): AuditorCollector
    {
        $collector = $this->debugbar()->getCollector('auditor');
        $this->assertInstanceOf(AuditorCollector::class, $collector);

        return $collector;
    }

    private function debugbar(): LaravelDebugbar
    {
        $debugbar = $this->app->make(LaravelDebugbar::class);
        $debugbar->enable();
        $debugbar->boot();

        return $debugbar;
    }
}
