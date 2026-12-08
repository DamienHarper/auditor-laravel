<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests;

use DH\Auditor\Contract\DiffLabelResolverInterface;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Label\DiffLabelResolverLocator;
use DH\AuditorLaravel\Support\ContainerCallable;
use DH\AuditorLaravel\Tests\Fixtures\IgnoreDraftBody;
use DH\AuditorLaravel\Tests\Fixtures\Labels\AbstractLabel;
use DH\AuditorLaravel\Tests\Fixtures\Labels\LabelledPost;
use DH\AuditorLaravel\Tests\Fixtures\Labels\PostLabel;
use DH\AuditorLaravel\Tests\Fixtures\Labels\TitleLabel;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Config\Repository;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;

/**
 * #[DiffLabel] resolvers, the "diff_label_resolvers" model option and the "entity_label_resolver" option.
 *
 * @internal
 */
#[CoversClass(AuditorServiceProvider::class)]
#[CoversClass(DiffLabelResolverLocator::class)]
final class LabelsTest extends TestCase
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

    public function testTheProviderFindsTheResolversWithTheLocator(): void
    {
        $this->assertInstanceOf(DiffLabelResolverLocator::class, $this->app->make(EloquentProvider::class)->getDiffLabelResolverLocator());
        $this->assertNull($this->app->make(Configuration::class)->getEntityLabelResolver());
    }

    public function testAnAttributeResolverIsBuiltByTheContainerWithoutBeingBound(): void
    {
        $this->assertFalse($this->app->bound(TitleLabel::class));

        LabelledPost::create(['title' => 'Hello', 'body' => 'Body']);

        $this->assertSame(['label' => 'Title: Hello', 'value' => 'Hello'], $this->entries(LabelledPost::class)[0]->getDiffs()['title']['new'] ?? null);
    }

    public function testAnAutowiredResolverGetsItsDependencies(): void
    {
        $this->app->make('config')->set('auditor_test.title_prefix', 'Configured: ');

        LabelledPost::create(['title' => 'Hello', 'body' => 'Body']);

        $this->assertSame('Configured: Hello', $this->entries(LabelledPost::class)[0]->getDiffs()['title']['new']['label'] ?? null);
    }

    public function testAResolverBoundByTheApplicationIsUsed(): void
    {
        $this->app->instance(TitleLabel::class, new TitleLabel(new Repository(['auditor_test' => ['title_prefix' => 'Bound: ']])));

        LabelledPost::create(['title' => 'Hello', 'body' => 'Body']);

        $this->assertSame('Bound: Hello', $this->entries(LabelledPost::class)[0]->getDiffs()['title']['new']['label'] ?? null);
    }

    public function testAValueWithoutLabelIsStoredAsIs(): void
    {
        LabelledPost::create(['title' => 'Untitled', 'body' => 'Body']);

        $this->assertSame('Untitled', $this->entries(LabelledPost::class)[0]->getDiffs()['title']['new'] ?? null);
    }

    #[DefineEnvironment('labelTitlesInTheConfiguration')]
    public function testTheModelOptionSetsResolvers(): void
    {
        Post::create(['title' => 'Hello', 'body' => 'Body']);

        $diffs = $this->entries(Post::class)[0]->getDiffs();
        $this->assertSame(['label' => 'Title: Hello', 'value' => 'Hello'], $diffs['title']['new'] ?? null);
        $this->assertSame('Body', $diffs['body']['new'] ?? null);
    }

    #[TestWith(['title'])]
    #[TestWith([[TitleLabel::class]])]
    #[TestWith([['title' => 42]])]
    #[TestWith([['title' => IgnoreDraftBody::class]])]
    #[TestWith([['title' => 'App\Audit\Missing']])]
    #[TestWith([['title' => DiffLabelResolverInterface::class]])]
    #[TestWith([['title' => AbstractLabel::class]])]
    #[TestWith([['title' => new TitleLabel(new Repository())]])]
    public function testTheModelOptionIsChecked(mixed $value): void
    {
        $this->assertTheModelOptionIsRefused($value);
    }

    public function testTheModelOptionMustBeAnArray(): void
    {
        $this->assertTheModelOptionIsRefused(new \ArrayObject(['title' => TitleLabel::class]));
    }

    public function testTheModelOptionTakesAResolverBoundByTheApplication(): void
    {
        $this->app->bind(AbstractLabel::class, TitleLabel::class);
        $this->app->make('config')->set('auditor.entities', [Post::class => ['diff_label_resolvers' => ['title' => AbstractLabel::class]]]);
        $this->app->forgetInstance(Configuration::class);

        $this->assertSame(['title' => AbstractLabel::class], $this->app->make(Configuration::class)->getEntities()[Post::class]['diff_label_resolvers'] ?? null);
    }

    #[DefineEnvironment('labelPostsWithTheirTitle')]
    public function testTheEntityLabelResolverLabelsTheSource(): void
    {
        $resolver = $this->app->make(Configuration::class)->getEntityLabelResolver();
        $this->assertInstanceOf(ContainerCallable::class, $resolver);
        $this->assertInstanceOf(PostLabel::class, $resolver->resolve());

        Post::create(['title' => 'Hello', 'body' => 'Body']);

        $this->assertSame('Post "Hello"', $this->entries(Post::class)[0]->getDiffSource()['label'] ?? null);
    }

    public function testTheEntityLabelResolverRefusesAnythingElse(): void
    {
        $this->app->make('config')->set('auditor.entity_label_resolver', 42);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The "auditor.entity_label_resolver" option must be a callable or the name of an invokable class, int given.');

        $this->app->make(Configuration::class);
    }

    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        // #[DefineEnvironment] runs first: keep the models it sets
        if ([] === $app['config']->get('auditor.entities', [])) {
            $app['config']->set('auditor.entities', [Post::class => [], LabelledPost::class => []]);
        }
    }

    protected function labelTitlesInTheConfiguration(Application $app): void
    {
        $app['config']->set('auditor.entities', [Post::class => ['diff_label_resolvers' => ['title' => TitleLabel::class]]]);
    }

    protected function labelPostsWithTheirTitle(Application $app): void
    {
        $app['config']->set('auditor.entity_label_resolver', PostLabel::class);
    }

    private function assertTheModelOptionIsRefused(mixed $value): void
    {
        $this->app->make('config')->set('auditor.entities', [Post::class => ['diff_label_resolvers' => $value]]);
        $this->app->forgetInstance(Configuration::class);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The "diff_label_resolvers" option of model "%s" must map field names to resolvers: instantiable classes implementing %s, or bound to one.', Post::class, DiffLabelResolverInterface::class));

        $this->app->make(Configuration::class);
    }

    /**
     * @param class-string $model
     *
     * @return list<Entry>
     */
    private function entries(string $model): array
    {
        return array_values($this->app->make(Reader::class)->createQuery($model)->execute());
    }
}
