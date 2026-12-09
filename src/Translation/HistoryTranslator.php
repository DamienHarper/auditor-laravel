<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Translation;

use DH\AuditorLaravel\History\HistoryPhraser;
use DH\AuditorLaravel\History\TranslatedFieldLabelResolver;
use Illuminate\Container\Container;
use Illuminate\Contracts\Translation\Translator as LaravelTranslator;
use Illuminate\Translation\Translator as LaravelFileTranslator;
use Symfony\Component\Translation\Loader\ArrayLoader;
use Symfony\Component\Translation\MessageCatalogueInterface;
use Symfony\Component\Translation\Translator;

/**
 * The translator of the phrases of the histories: a Symfony translator, for the ICU MessageFormat of the phrases, whose
 * messages are the "auditor::history" (phrases) and "auditor::fields" (names of the models and labels of their
 * attributes) language files of Laravel, overridable in lang/vendor/auditor/{locale}/. It follows the locale of the
 * Laravel translator, read at each call (Octane requests set their own).
 *
 * @internal built by the service provider for HistoryPhraser and TranslatedFieldLabelResolver
 */
final class HistoryTranslator extends Translator
{
    /**
     * Laravel language groups, by domain of the phraser.
     */
    private const array GROUPS = [
        HistoryPhraser::DOMAIN.MessageCatalogueInterface::INTL_DOMAIN_SUFFIX => 'auditor::history',
        TranslatedFieldLabelResolver::DOMAIN.MessageCatalogueInterface::INTL_DOMAIN_SUFFIX => 'auditor::fields',
    ];

    /**
     * Locales whose language files were added.
     *
     * @var array<string, true>
     */
    private array $added = [];

    public function __construct()
    {
        parent::__construct('en');
        $this->addLoader('array', new ArrayLoader());
    }

    public function getLocale(): string
    {
        return $this->laravel()->getLocale();
    }

    public function trans(?string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $this->followFallback();

        return parent::trans($id, $parameters, $domain, $locale);
    }

    public function getCatalogue(?string $locale = null): MessageCatalogueInterface
    {
        $this->followFallback();

        return parent::getCatalogue($locale);
    }

    /**
     * Adds the language files of a locale and of its fallback locales before its catalogue is built. All of them
     * first: Symfony builds the catalogues of the fallback locales through this method too, and adding a resource to
     * a fallback locale clears every catalogue, the one being built included.
     */
    protected function initializeCatalogue(string $locale): void
    {
        $laravel = self::laravel();
        foreach ([$locale, ...$this->computeFallbackLocales($locale)] as $added) {
            if (!\is_string($added) || isset($this->added[$added])) {
                continue;
            }

            $this->added[$added] = true;
            foreach (self::GROUPS as $domain => $group) {
                // the messages of that locale only: Symfony applies the fallback locales itself
                $messages = $laravel instanceof LaravelFileTranslator ? $laravel->get($group, [], $added, false) : $laravel->get($group, [], $added);
                if (\is_array($messages)) {
                    $this->addResource('array', self::flatten($messages), $added, $domain);
                }
            }
        }

        parent::initializeCatalogue($locale);
    }

    /**
     * The fallback locale of the Laravel translator (setFallbackLocales() does nothing when it did not change).
     */
    private function followFallback(): void
    {
        $laravel = $this->laravel();
        $fallback = method_exists($laravel, 'getFallback') ? $laravel->getFallback() : null;
        $this->setFallbackLocales(\is_string($fallback) && '' !== $fallback ? [$fallback] : []);
    }

    private function laravel(): LaravelTranslator
    {
        return Container::getInstance()->make('translator');
    }

    /**
     * Nested arrays as dotted keys: ['default' => ['created' => '…']] gives "default.created". A key may hold dots
     * already ("App\Models\Post.title").
     *
     * @param array<array-key, mixed> $messages
     *
     * @return array<string, string>
     */
    private static function flatten(array $messages, string $prefix = ''): array
    {
        $flat = [];
        foreach ($messages as $key => $message) {
            if (\is_array($message)) {
                $flat += self::flatten($message, $prefix.$key.'.');
            } elseif (\is_string($message)) {
                $flat[$prefix.$key] = $message;
            }
        }

        return $flat;
    }
}
