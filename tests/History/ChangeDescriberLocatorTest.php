<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\History;

use DH\Auditor\History\Change;
use DH\Auditor\History\HistoryItem;
use DH\AuditorLaravel\Attribute\AsChangeDescriber;
use DH\AuditorLaravel\History\ChangeDescriberInterface;
use DH\AuditorLaravel\History\ChangeDescriberLocator;
use DH\AuditorLaravel\History\Phrase;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\Fixtures\Viewer\PostTitleDescriber;
use DH\AuditorLaravel\Tests\TestCase;
use Illuminate\Container\EntryNotFoundException;
use Illuminate\Contracts\Container\BindingResolutionException;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(ChangeDescriberLocator::class)]
final class ChangeDescriberLocatorTest extends TestCase
{
    public function testKeysTheDescribersAsTheirAttributesSay(): void
    {
        $locator = new ChangeDescriberLocator([PostTitleDescriber::class]);

        $this->assertTrue($locator->has(Post::class.'::title'));
        $this->assertTrue($locator->has(Post::class));
        $this->assertFalse($locator->has(Post::class.'::body'));
        $this->assertInstanceOf(PostTitleDescriber::class, $locator->get(Post::class.'::title'));
    }

    public function testBuildsTheDescribersWithTheCurrentContainer(): void
    {
        $describer = new PostTitleDescriber();
        $this->app->instance(PostTitleDescriber::class, $describer);

        $this->assertSame($describer, new ChangeDescriberLocator([PostTitleDescriber::class])->get(Post::class));
    }

    public function testRefusesAnUnknownKey(): void
    {
        $this->expectException(EntryNotFoundException::class);
        $this->expectExceptionMessage('No change describer describes the changes of '.Post::class.'::body.');

        new ChangeDescriberLocator([PostTitleDescriber::class])->get(Post::class.'::body');
    }

    public function testRefusesABindingThatGivesSomethingElse(): void
    {
        $this->app->instance(PostTitleDescriber::class, new \stdClass());

        $this->expectException(BindingResolutionException::class);
        $this->expectExceptionMessage('The container gives a stdClass for "'.PostTitleDescriber::class.'"');

        new ChangeDescriberLocator([PostTitleDescriber::class])->get(Post::class);
    }

    public function testRefusesWhatIsNoDescriberClass(): void
    {
        foreach ([[\stdClass::class, '"stdClass"'], [42, 'int'], ['App\Unknown', '"App\Unknown"']] as [$class, $named]) {
            try {
                new ChangeDescriberLocator([$class]);
                $this->fail('A non describer is refused.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertSame(\sprintf('The "change_describers" option lists %s, which is not a class implementing %s.', $named, ChangeDescriberInterface::class), $exception->getMessage());
            }
        }
    }

    public function testRefusesADescriberWithoutAttribute(): void
    {
        $describer = new class implements ChangeDescriberInterface {
            public function describe(Change $change, HistoryItem $item): Phrase
            {
                return Phrase::of('');
            }
        };

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('needs an #['.AsChangeDescriber::class.'] attribute naming the model it describes.');

        new ChangeDescriberLocator([$describer::class]);
    }

    public function testRefusesAnEmptyModelOrField(): void
    {
        $noModel = new #[AsChangeDescriber(entity: '')] class implements ChangeDescriberInterface {
            public function describe(Change $change, HistoryItem $item): Phrase
            {
                return Phrase::of('');
            }
        };
        $noField = new #[AsChangeDescriber(entity: Post::class, field: '')] class implements ChangeDescriberInterface {
            public function describe(Change $change, HistoryItem $item): Phrase
            {
                return Phrase::of('');
            }
        };

        foreach ([$noModel::class, $noField::class] as $class) {
            try {
                new ChangeDescriberLocator([$class]);
                $this->fail('An empty model or field is refused.');
            } catch (\InvalidArgumentException $exception) {
                $this->assertStringContainsString('needs a model class and, when given, a field name.', $exception->getMessage());
            }
        }
    }

    public function testRefusesTwoDescribersOfTheSameChanges(): void
    {
        $other = new #[AsChangeDescriber(entity: Post::class, field: 'title')] class implements ChangeDescriberInterface {
            public function describe(Change $change, HistoryItem $item): Phrase
            {
                return Phrase::of('');
            }
        };

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(\sprintf('The change describers %s and %s both describe the changes of %s::title.', PostTitleDescriber::class, $other::class, Post::class));

        new ChangeDescriberLocator([PostTitleDescriber::class, $other::class]);
    }
}
