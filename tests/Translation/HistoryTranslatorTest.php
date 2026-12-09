<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Translation;

use DH\AuditorLaravel\History\HistoryPhraser;
use DH\AuditorLaravel\History\TranslatedFieldLabelResolver;
use DH\AuditorLaravel\Tests\Fixtures\Post;
use DH\AuditorLaravel\Tests\TestCase;
use DH\AuditorLaravel\Translation\HistoryTranslator;
use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * @internal
 */
#[CoversClass(HistoryTranslator::class)]
final class HistoryTranslatorTest extends TestCase
{
    protected function tearDown(): void
    {
        new Filesystem()->deleteDirectory($this->app->langPath('vendor/auditor'));
        parent::tearDown();
    }

    public function testFollowsTheLocaleOfLaravel(): void
    {
        $translator = $this->app->make(HistoryTranslator::class);

        $this->assertSame('en', $translator->getLocale());
        $this->assertSame('created Post “#1”', $this->created($translator));

        $this->app->setLocale('fr');
        $this->assertSame('fr', $translator->getLocale());
        $this->assertSame('a créé Post « #1 »', $this->created($translator));
    }

    public function testFollowsTheFallbackLocaleOfLaravel(): void
    {
        $translator = $this->app->make(HistoryTranslator::class);
        $this->app->setLocale('pt');

        $this->assertSame('created Post “#1”', $this->created($translator), 'The fallback locale of the application.');

        $this->app->make('translator')->setFallback('fr');
        $this->assertSame('a créé Post « #1 »', $this->created($translator), 'A fallback locale changed at runtime.');
    }

    public function testTheApplicationOverridesTheMessages(): void
    {
        $files = new Filesystem();
        $files->ensureDirectoryExists($this->app->langPath('vendor/auditor/en'));
        $files->put($this->app->langPath('vendor/auditor/en/history.php'), "<?php return ['default' => ['created' => 'wrote {entity} {label}']];");
        $files->put($this->app->langPath('vendor/auditor/en/fields.php'), '<?php return ['.var_export(Post::class, true)." => ['title' => 'Headline', 'count' => '{count, plural, one {# post} other {# posts}}']];");

        $translator = $this->app->make(HistoryTranslator::class);

        $this->assertSame('wrote Post #1', $this->created($translator));
        $this->assertSame('changed {field}: {old} → {new}', $translator->getCatalogue()->get('default.changed', HistoryPhraser::DOMAIN), 'The other messages of the package are kept.');
        $this->assertSame('Headline', $translator->trans(Post::class.'.title', [], TranslatedFieldLabelResolver::DOMAIN));
        $this->assertSame('2 posts', $translator->trans(Post::class.'.count', ['count' => 2], TranslatedFieldLabelResolver::DOMAIN), 'The labels are ICU messages too.');
    }

    private function created(HistoryTranslator $translator): string
    {
        return $translator->trans('default.created', ['entity' => 'Post', 'label' => '#1'], HistoryPhraser::DOMAIN);
    }
}
