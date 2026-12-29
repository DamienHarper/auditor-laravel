<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\History;

use DH\Auditor\Model\Entry;
use DH\AuditorLaravel\History\HistoryPhraser;
use DH\AuditorLaravel\History\TranslatedFieldLabelResolver;
use DH\AuditorLaravel\Translation\HistoryTranslator;
use Symfony\Component\Translation\MessageCatalogueInterface;

/**
 * Builders shared by the history tests: audit entries, a translator loaded with the phrases of the package.
 */
trait HistoryFixtures
{
    /**
     * The translator of the phrases in a locale (the one of the Laravel translator, which it follows), with messages of
     * the application on top of the language files of the package, as lang/vendor/auditor/ would give them.
     *
     * @param array<string, string>                $messages application messages of the "auditor::history" file (ICU)
     * @param array<string, string>                $fields   application messages of the "auditor::fields" file (ICU)
     * @param array<string, array<string, string>> $plain    application messages without ICU, by domain then key
     */
    private function translator(string $locale = 'en', array $messages = [], array $fields = [], array $plain = []): HistoryTranslator
    {
        $this->app->setLocale($locale);
        $translator = new HistoryTranslator();
        // the language files of the package first, so that the messages of the test override them
        $translator->getCatalogue($locale);
        $translator->addResource('array', $messages, $locale, HistoryPhraser::DOMAIN.MessageCatalogueInterface::INTL_DOMAIN_SUFFIX);
        $translator->addResource('array', $fields, $locale, TranslatedFieldLabelResolver::DOMAIN.MessageCatalogueInterface::INTL_DOMAIN_SUFFIX);
        foreach ($plain as $domain => $plainMessages) {
            $translator->addResource('array', $plainMessages, $locale, $domain);
        }

        return $translator;
    }

    /**
     * An audit entry in the schema v2 format.
     *
     * @param array<string, mixed> $changes field => ['old' => …, 'new' => …] (update, insert, remove), or the
     *                                      source/target blocks of an association
     * @param array<string, mixed> $blame
     */
    private static function entry(
        string $type,
        string $entity,
        string $objectId,
        array $changes = [],
        ?string $label = null,
        string $transactionId = '01JTX',
        array $blame = ['username' => 'alice', 'user_firewall' => 'main'],
        int|string|null $userId = 1,
        ?string $rootPath = null,
        int $id = 1,
        bool $snapshot = false,
        ?array $target = null,
        ?string $field = null,
        bool $direct = false,
    ): Entry {
        $source = ['id' => $objectId, 'class' => $entity, 'label' => $label, 'table' => 'post'];
        if (null !== $field) {
            $source['field'] = $field;
        }

        $diffs = null === $target
            ? ['source' => $source, 'changes' => $changes]
            : ['source' => $source, 'target' => $target, 'is_owning_side' => true, 'join_table' => 'post__tag'];
        if ($snapshot) {
            $diffs['snapshot'] = true;
        }

        if ($direct) {
            $diffs['direct'] = true;
        }

        $deep = array_keys(array_filter($changes, static fn (mixed $diff): bool => \is_array($diff) && !\array_key_exists('old', $diff) && !\array_key_exists('new', $diff)));
        if (null === $target && [] !== $deep) {
            $diffs['deep_diffs'] = $deep;
        }

        return Entry::fromArray([
            'id' => $id,
            'schema_version' => 2,
            'type' => $type,
            'object_id' => $objectId,
            'transaction_id' => $transactionId,
            'diffs' => json_encode($diffs, JSON_THROW_ON_ERROR),
            'blame_id' => $userId,
            'blame' => json_encode($blame, JSON_THROW_ON_ERROR),
            'created_at' => new \DateTimeImmutable('2026-11-22 18:41:00'),
            'entity' => $entity,
            'root_path' => $rootPath,
        ]);
    }

    /**
     * Association summary of a collection element, as written in the target block of an association entry.
     *
     * @return array<string, mixed>
     */
    private static function target(string $class, int|string $id, ?string $label, string $field = 'posts'): array
    {
        return ['id' => $id, 'class' => $class, 'label' => $label, 'table' => 'tag', 'field' => $field];
    }
}
