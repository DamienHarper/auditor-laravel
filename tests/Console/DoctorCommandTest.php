<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Console;

use DH\Auditor\Auditor;
use DH\Auditor\Provider\Eloquent\Configuration as EloquentProviderConfiguration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Console\DoctorCommand;
use DH\AuditorLaravel\Tests\Debugbar\DiagnosticSchemaTrait;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Article;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\ArticleTag;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Remark;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Tag;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\AbstractArticle;
use DH\AuditorLaravel\Tests\Fixtures\Discovery\Broken;
use DH\AuditorLaravel\Tests\Fixtures\History\Tag as HistoryTag;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(DoctorCommand::class)]
final class DoctorCommandTest extends TestCase
{
    use DiagnosticSchemaTrait;

    /** @var list<string> */
    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->createTables();
        $this->discover('Diagnostic');
    }

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            @unlink($file);
        }

        parent::tearDown();
    }

    public function testNoError(): void
    {
        [$code, $output] = $this->doctor();

        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('✓ Model discovery', $output);
        $this->assertStringContainsString('✓ Audit tables', $output);
        // The relation without pivot class is a warning, the model that is not audited a note
        $this->assertStringContainsString('! Many-to-many relations', $output);
        $this->assertStringContainsString('plainTags', $output);
        $this->assertStringContainsString(Tag::class, $output);
        $this->assertStringContainsString('No error found.', $output);
        $this->assertStringContainsString('restart the queue workers and Octane', $output);
        $this->assertStringContainsString('the statements of the query builder', $output);
        $this->assertStringContainsString('unless the "direct_queries" option is "audit"', $output);
        $this->assertStringNotContainsString('the pivot tables', $output);
        $this->assertStringNotContainsString('direct_queries_unsupported', $output);
    }

    public function testDirectQueriesAuditedForEveryModel(): void
    {
        $this->directQueries('audit', [Article::class => [], Remark::class => ['enabled' => false, 'direct_queries' => 'ignore']]);

        [$code, $output] = $this->doctor();

        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('the statements of the query builder', $output);
        $this->assertStringNotContainsString('saveQuietly()', $output);
        $this->assertStringNotContainsString('direct_queries', $output);
        $this->assertStringContainsString('the pivot tables changed without the methods of their relation', $output);
        $this->assertStringContainsString('what the database changes by itself', $output);
    }

    public function testDirectQueriesAuditedForSomeModels(): void
    {
        $this->directQueries('ignore', [Article::class => ['direct_queries' => 'audit'], Remark::class => ['direct_queries' => 'warn']]);

        $exception = 'except on the tables "direct_queries" audits';
        $this->assertStringContainsString($exception, $this->doctor()[1]);
        $this->assertStringContainsString($exception, $this->doctor(Remark::class)[1]);
        $this->assertStringNotContainsString('the statements of the query builder', $this->doctor(Article::class)[1]);
    }

    public function testDirectQueriesOnAPivotTableAreNeverAudited(): void
    {
        $this->directQueries('audit', [Article::class => [], ArticleTag::class => []]);
        $this->assertStringContainsString('except on the tables "direct_queries" audits', $this->doctor()[1]);
        $this->assertStringNotContainsString('the statements of the query builder', $this->doctor(Article::class)[1]);

        $this->assertStringContainsString('the statements of the query builder', $this->doctor(ArticleTag::class)[1]);
    }

    public function testDirectQueriesThatCannotBeAuditedAreOnlyLogged(): void
    {
        $this->app->make('config')->set('auditor.direct_queries_unsupported', 'log');

        $this->directQueries('audit', [Article::class => []]);
        $this->assertStringContainsString('with "direct_queries_unsupported" set to "log"', $this->doctor()[1]);

        $this->directQueries('warn', [Article::class => []]);
        $this->assertStringNotContainsString('direct_queries_unsupported', $this->doctor()[1]);
    }

    public function testAnErrorFails(): void
    {
        Schema::drop('articles_audit');

        [$code, $output] = $this->doctor();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('✗ Audit tables', $output);
        $this->assertStringContainsString('articles_audit', $output);
        $this->assertStringContainsString('Changes are not audited, or cannot be written', $output);
        $this->assertStringNotContainsString('No error found.', $output);

        // The findings about the other models are left out
        [$code, $output] = $this->doctor('Remark');
        $this->assertSame(0, $code, $output);
        $this->assertStringNotContainsString('articles_audit', $output);
        [$code] = $this->doctor('Article');
        $this->assertSame(1, $code);

        Schema::drop('remarks_audit');
        [, $output] = $this->doctor('Remark');
        $this->assertStringContainsString('2 audit table(s) are missing', $output);
    }

    public function testAModelIsExplainedColumnByColumn(): void
    {
        Article::create(['title' => 'First']);

        [$code, $output] = $this->doctor('Article');
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('Audited: yes', $output);
        $this->assertStringContainsString('Audit table: articles_audit', $output);
        $this->assertMatchesRegularExpression('/Last entry: \d{4}-/', $output);
        $this->assertMatchesRegularExpression('/\| title\s+\| yes\s+\|\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| views\s+\| no\s+\| the field has an #\[Ignore]/', $output);
        $this->assertMatchesRegularExpression('/\| tags\(\)\s+\| yes\s+\|\s+\|/', $output);
        $this->assertMatchesRegularExpression('/\| plainTags\(\)\s+\| no\s+\| the relation is ignored, or has no pivot class/', $output);

        [, $output] = $this->doctor(Remark::class);
        $this->assertStringContainsString('Last entry: none', $output);
    }

    public function testAModelThatIsNotAuditedFails(): void
    {
        [$code, $output] = $this->doctor('Tag');

        $this->assertSame(1, $code);
        $this->assertStringContainsString('Audited: no, the model is not one of the audited models', $output);
        $this->assertStringContainsString('Audit table: none', $output);
        $this->assertStringNotContainsString('| Column', $output);
    }

    public function testUnknownAndAmbiguousModels(): void
    {
        [$code, $output] = $this->doctor('Unknown');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('No model is named "Unknown"', $output);

        $this->discover('Diagnostic', 'History');
        [$code, $output] = $this->doctor('Tag');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('"Tag" is ambiguous: '.Tag::class.', '.HistoryTag::class.'.', $output);
    }

    public function testDisabledAuditing(): void
    {
        $this->app->make(Auditor::class)->getConfiguration()->disable();

        [$code, $output] = $this->doctor();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('✗ Auditor', $output);
    }

    public function testDiscoveryProblems(): void
    {
        $this->app->make('config')->set('auditor.discover', [__DIR__.'/../Fixtures/Discovery', '/missing']);

        [$code, $output] = $this->doctor();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('✗ Model discovery', $output);
        $this->assertStringContainsString('The "discover" directory /missing does not exist', $output);
        $this->assertStringContainsString('"'.Broken::class.'" is skipped, its class cannot be loaded', $output);
    }

    public function testAMarkedModelOutsideOfTheDiscoveredDirectories(): void
    {
        $file = app_path('Post.php');
        $this->files[] = $file;
        // the class is the one of the fixtures: only its name is read from the file
        file_put_contents($file, '<?php namespace DH\AuditorLaravel\Tests\Fixtures; use Auditable; class Post extends Model {}');

        [$code, $output] = $this->doctor();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('"'.Post::class.'" has an #[Auditable] attribute but is not one of the audited models', $output);
    }

    public function testModelsThatCannotBeLoaded(): void
    {
        $this->app->make(EloquentProvider::class)->getConfiguration()->setEntities([AbstractArticle::class => []]);

        [$code, $output] = $this->doctor('Article');
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The audited models cannot be loaded', $output);
    }

    public function testAStaleCacheOfTheModels(): void
    {
        $this->app->make('config')->set('auditor.entities', [Article::class => []]);
        $this->cache([Article::class, Post::class]);
        [$code, $output] = $this->doctor();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('out of date, these ones are not audited: '.Remark::class.'.', $output);
        $this->assertStringContainsString('no #[Auditable] any more: '.Post::class.'.', $output);

        $this->app->make('config')->set('auditor.entities', [Article::class => [], Remark::class => []]);
        $this->cache([Article::class]);
        [$code, $output] = $this->doctor();
        $this->assertSame(0, $code, $output);

        $this->app->make('config')->set('auditor.entities', []);
        $this->cache([Remark::class, Article::class]);
        [$code, $output] = $this->doctor();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('✓ Model discovery', $output);
    }

    public function testAStaleConfigurationCache(): void
    {
        $cache = $this->app->getCachedConfigPath();
        $this->files[] = $cache;
        $this->files[] = config_path('auditor.php');
        file_put_contents(config_path('auditor.php'), '<?php return [];');
        [$code, $output] = $this->doctor();
        $this->assertSame(0, $code, $output);

        $this->app->instance('config_loaded_from_cache', true);
        file_put_contents($cache, '<?php return [];');
        touch($cache, time() - 60);

        [$code, $output] = $this->doctor();
        $this->assertSame(0, $code, $output);
        $this->assertStringContainsString('config/auditor.php changed since the configuration was cached', $output);

        touch($cache, time() + 60);
        [, $output] = $this->doctor();
        $this->assertStringNotContainsString('config/auditor.php changed', $output);
    }

    /**
     * @param array<class-string, array<string, mixed>> $entities
     */
    private function directQueries(string $mode, array $entities): void
    {
        $config = $this->app->make('config');
        $config->set('auditor.direct_queries', $mode);
        $config->set('auditor.entities', $entities);
        foreach ([EloquentProviderConfiguration::class, EloquentProvider::class, Auditor::class] as $service) {
            $this->app->forgetInstance($service);
        }

        // registers itself on the auditor
        $this->app->make(EloquentProvider::class);
    }

    /**
     * @return array{int, string}
     */
    private function doctor(?string $model = null): array
    {
        $kernel = $this->app->make(Kernel::class);
        $code = $kernel->call('audit:doctor', null === $model ? [] : ['model' => $model]);

        // Laravel wraps the lines of its components
        return [$code, (string) preg_replace('/[ \t]*\n[ \t]+(?=\S)(?![✓✗!|→])/u', ' ', $kernel->output())];
    }

    private function discover(string ...$directories): void
    {
        $this->app->make('config')->set('auditor.discover', \array_map(static fn (string $directory): string => __DIR__.'/../Fixtures/'.$directory, $directories));
    }

    /**
     * @param list<class-string> $models
     */
    private function cache(array $models): void
    {
        $file = AuditorServiceProvider::discoveredModelsCachePath($this->app);
        $this->files[] = $file;
        file_put_contents($file, '<?php return '.var_export($models, true).';');
    }
}
