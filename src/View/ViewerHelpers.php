<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\View;

use DH\Auditor\Contract\FieldLabelResolverInterface;
use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\Change;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\User\User;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\History\Fragment;
use DH\AuditorLaravel\History\HistoryPhraser;
use DH\AuditorLaravel\History\ObjectUrl;
use DH\AuditorLaravel\History\ObjectUrlResolverInterface;
use DH\AuditorLaravel\History\Part\ObjectReference;
use DH\AuditorLaravel\History\Phrase;
use DH\AuditorLaravel\Tests\View\ViewerHelpersTest;
use DH\AuditorLaravel\Viewer\AuditViewerUrlGenerator;
use DH\AuditorLaravel\Viewer\ObjectExistence;
use DH\AuditorLaravel\Viewer\ViewableEntity;
use DH\AuditorLaravel\Viewer\WordDiff;
use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;

/**
 * The helpers of the views of the viewer and of the <x-auditor::history> component, given to them as $auditor (the
 * equivalent of the Twig functions and filters of auditor-bundle). Applications may call them in their own views
 * through the container: app(ViewerHelpers::class)->phrase($item).
 *
 * @see ViewerHelpersTest
 */
final readonly class ViewerHelpers
{
    /**
     * Share of the longest text that the change keeps, from which the changed words are shown in place.
     */
    private const float KEPT_INLINE = 0.4;

    /**
     * Length up to which two values whose words mostly changed are shown as old → new rather than one above the other.
     */
    private const int SHORT = 40;

    private const array DATE_FORMATS = [
        'none' => \IntlDateFormatter::NONE,
        'short' => \IntlDateFormatter::SHORT,
        'medium' => \IntlDateFormatter::MEDIUM,
        'long' => \IntlDateFormatter::LONG,
        'full' => \IntlDateFormatter::FULL,
    ];

    private const int SECONDS_PER_MINUTE = 60;

    private const int SECONDS_PER_HOUR = 3_600;

    private const int SECONDS_PER_DAY = 86_400;

    private const int SECONDS_PER_WEEK = 604_800;

    public function __construct(
        private HistoryPhraser $phraser,
        private Reader $reader,
        private FieldLabelResolverInterface $fieldLabelResolver,
        private AuditViewerUrlGenerator $urlGenerator,
        private ViewableEntity $viewable,
        private ?ObjectUrlResolverInterface $urlResolver = null,
    ) {}

    /**
     * The view the pages of the viewer extend (viewer.layout), read when a page is rendered.
     */
    public function layout(): string
    {
        $config = Container::getInstance()->make('config');
        \assert($config instanceof Repository);

        return AuditorServiceProvider::viewerOptions($config->get('auditor.viewer'))['layout'];
    }

    /**
     * The phrase of an action, a fragment or a phrase, as HTML: values in <strong>, object references through
     * auditor::history.object-reference (linked when the reader may see them).
     */
    public function phrase(Fragment|HistoryItem|Phrase $phrase): HtmlString
    {
        return new HtmlString(Container::getInstance()->make(Factory::class)->make('auditor::history.phrase', ['phrase' => $this->toPhrase($phrase)])->render());
    }

    /**
     * The phrase rendered once for every width: below the sm breakpoint, only its first fragments followed by "and 4
     * other changes", as shorten() tells it (the rest is hidden, the summary shown, by CSS classes).
     */
    public function phraseNarrow(HistoryItem|Phrase $phrase, int $fragments): HtmlString
    {
        $phrase = $this->toPhrase($phrase);
        if (\count($phrase->fragments) <= $fragments) {
            return $this->phrase($phrase);
        }

        return new HtmlString(Container::getInstance()->make(Factory::class)->make('auditor::history.phrase-narrow', [
            'head' => $phrase->getPartsOf(0, $fragments),
            'rest' => $phrase->getPartsOf($fragments),
            'summary' => $this->phraser->shorten($phrase, $fragments)->getPartsOf($fragments),
        ])->render());
    }

    /**
     * The phrase without markup.
     */
    public function phraseText(Fragment|HistoryItem|Phrase $phrase): string
    {
        return (string) $this->toPhrase($phrase);
    }

    /**
     * The first fragments of a phrase, followed by "and 4 other changes".
     */
    public function shorten(HistoryItem|Phrase $phrase, int $fragments): Phrase
    {
        return $this->phraser->shorten($this->toPhrase($phrase), $fragments);
    }

    /**
     * What an action was done on ("on Post “Why audit?”"), or null; see HistoryPhraser::context().
     */
    public function context(HistoryItem $item, ?string $rootClass = null, int|string|null $rootId = null): ?Phrase
    {
        return $this->phraser->context($item, $rootClass, null === $rootId ? null : (string) $rootId);
    }

    /**
     * Name of a model, from the "auditor::fields" language file (key FQCN), or its short class name.
     */
    public function entityName(string $entity, int $count = 1): string
    {
        return $this->phraser->entityName($entity, $count);
    }

    public function author(HistoryItem $item): string
    {
        return $this->phraser->author($item);
    }

    /**
     * Name of the user of an action, without the AI agent that acted for them, or null.
     */
    public function user(HistoryItem $item): ?string
    {
        return $this->phraser->user($item);
    }

    /**
     * Where an object reference leads, or null.
     */
    public function objectUrl(ObjectReference $reference): ?ObjectUrl
    {
        return $this->urlResolver?->resolve($reference);
    }

    /**
     * Tells whether the object of a reference no longer exists, as far as the page checked it (see ObjectExistence).
     */
    public function isDeleted(ObjectReference $reference): bool
    {
        return Container::getInstance()->make(ObjectExistence::class)->isDeleted($reference);
    }

    /**
     * The action of a single entry, to tell its author or its phrase.
     */
    public function historyItem(Entry $entry): HistoryItem
    {
        return new HistoryItem((string) ($entry->transactionId ?? $entry->id), [$entry]);
    }

    /**
     * Tells whether the current user can open the audit stream of a model class (see ViewableEntity).
     *
     * @param class-string|Model $entity
     */
    public function isViewable(Model|string $entity): bool
    {
        return $this->viewable->isViewable($entity);
    }

    /**
     * Last change of each attribute of an audited model (its creation for an attribute never changed since: read the
     * value with Change::getValue()), or null for an attribute without audit entry. Every attribute is null when the
     * model is not audited, has no audit table, no key yet, or when the current user cannot view its audits.
     *
     * @param list<string> $fields
     *
     * @return array<string, ?Change>
     */
    public function lastChanges(Model $model, array $fields): array
    {
        $key = $model->getKey();
        if ($key instanceof \Stringable) {
            $key = (string) $key;
        }

        if (!\is_int($key) && (!\is_string($key) || '' === $key)) {
            return array_fill_keys($fields, null);
        }

        try {
            return $this->reader->getLastChanges($model::class, $key, $fields);
        } catch (AccessDeniedException|InvalidArgumentException) {
            // not audited, without audit table (skip_disabled_entities) or not viewable: a view gets nulls rather than an error
            return array_fill_keys($fields, null);
        }
    }

    public function lastChange(Model $model, string $field): ?Change
    {
        return $this->lastChanges($model, [$field])[$field] ?? null;
    }

    /**
     * Class of the user of an audit entry (its user_fqdn), or null when it tells nothing: the entries written before
     * user providers supplied the class of the user hold the class of the core User object instead.
     */
    public function userClass(?string $fqdn): ?string
    {
        return null === $fqdn || '' === $fqdn || User::class === $fqdn ? null : $fqdn;
    }

    /**
     * Label of an attribute, from the "auditor::fields" language file.
     *
     * @param class-string|Model $entity
     */
    public function fieldLabel(Model|string $entity, string $field): string
    {
        return $this->fieldLabelResolver->resolve(\is_string($entity) ? $entity : $entity::class, $field);
    }

    /**
     * Tells whether a node found inside a JSON deep diff is a leaf ({new}, {old} or {new, old}).
     * The root of a changeset is not a node: use Entry::isDeepDiff() to read it.
     */
    public function isDiffLeaf(mixed $node): bool
    {
        return \is_array($node) && Entry::isDiffLeaf($node);
    }

    /**
     * Word by word comparison of two texts, as runs of [kind, text] (kind: equal, delete, insert); null when the new
     * value is not a text, the old one neither a text nor null, or when they are too long to compare (see WordDiff).
     *
     * @return null|list<array{0: 'delete'|'equal'|'insert', 1: string}>
     */
    public function wordDiff(mixed $old, mixed $new): ?array
    {
        return (\is_string($old) || null === $old) && \is_string($new) ? WordDiff::diff($old ?? '', $new) : null;
    }

    /**
     * A value of the action details as it is shown: a text as it is, between quotes only when it would otherwise be
     * misread (see isAmbiguousText()), null as "null", any other value as JSON.
     */
    public function valueText(mixed $value): string
    {
        if (\is_string($value)) {
            return $this->isAmbiguousText($value) ? '"'.$value.'"' : $value;
        }

        return (string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    /**
     * Tells whether a text shown without quotes would be misread: empty, starting or ending with a white space, or
     * looking like a number, a boolean or null.
     */
    public function isAmbiguousText(string $text): bool
    {
        return '' === $text
            || mb_trim($text) !== $text
            || is_numeric($text)
            || \in_array(mb_strtolower($text), ['true', 'false', 'null'], true);
    }

    /**
     * How to show the change of a text into another one, with the runs of their word diff:
     * - inline: most of the text is kept, the changed words are shown in place;
     * - replace: short values whose words mostly changed, shown as old → new;
     * - stack: a longer text rewritten, the old text shown above the new one.
     *
     * Null when one of the values is not a text (null included) or when they are too long to compare.
     *
     * @return null|array{mode: 'inline'|'replace'|'stack', runs: list<array{0: 'delete'|'equal'|'insert', 1: string}>}
     */
    public function textChange(mixed $old, mixed $new): ?array
    {
        if (!\is_string($old) || !\is_string($new)) {
            return null;
        }

        $runs = WordDiff::diff($old, $new);
        if (null === $runs) {
            return null;
        }

        $kept = 0;
        foreach ($runs as [$kind, $text]) {
            if ('equal' === $kind) {
                $kept += mb_strlen(mb_trim($text));
            }
        }

        if ($kept / max(1, mb_strlen($old), mb_strlen($new)) >= self::KEPT_INLINE) {
            $mode = 'inline';
        } elseif (mb_strlen($old) <= self::SHORT && mb_strlen($new) <= self::SHORT) {
            $mode = 'replace';
        } else {
            $mode = 'stack';
        }

        return ['mode' => $mode, 'runs' => $runs];
    }

    /**
     * "3 minutes ago" for a date of the last week, the date and time of the locale otherwise.
     */
    public function timeAgo(\DateTimeInterface $date): string
    {
        $diff = time() - $date->getTimestamp();

        return match (true) {
            $diff < 0 || $diff >= self::SECONDS_PER_WEEK => $this->formatDateTime($date),
            $diff < self::SECONDS_PER_MINUTE => trans_choice('auditor::viewer.time_ago.seconds_ago', $diff),
            $diff < self::SECONDS_PER_HOUR => trans_choice('auditor::viewer.time_ago.minutes_ago', intdiv($diff, self::SECONDS_PER_MINUTE)),
            $diff < self::SECONDS_PER_DAY => trans_choice('auditor::viewer.time_ago.hours_ago', intdiv($diff, self::SECONDS_PER_HOUR)),
            default => trans_choice('auditor::viewer.time_ago.days_ago', intdiv($diff, self::SECONDS_PER_DAY)),
        };
    }

    /**
     * A date in the format of the locale, in its own timezone (format_datetime() of the Twig intl extension): each
     * part "none", "short", "medium", "long" or "full".
     */
    public function formatDateTime(\DateTimeInterface $date, string $dateFormat = 'medium', string $timeFormat = 'short'): string
    {
        $formatter = new \IntlDateFormatter(
            Container::getInstance()->make('translator')->getLocale(),
            self::DATE_FORMATS[$dateFormat] ?? throw new \InvalidArgumentException(\sprintf('Unknown date format "%s".', $dateFormat)),
            self::DATE_FORMATS[$timeFormat] ?? throw new \InvalidArgumentException(\sprintf('Unknown time format "%s".', $timeFormat)),
            $date->getTimezone(),
        );

        return $formatter->format($date) ?: $date->format('none' === $timeFormat ? 'Y-m-d' : ('none' === $dateFormat ? 'H:i' : 'Y-m-d H:i'));
    }

    /**
     * A date in the timezone of auditor, in which the dates of the entries are shown (the integrity dates are kept in
     * UTC).
     */
    public function inAuditorTimezone(\DateTimeInterface $date): \DateTimeImmutable
    {
        return \DateTimeImmutable::createFromInterface($date)->setTimezone(new \DateTimeZone($this->reader->getProvider()->getAuditor()->getConfiguration()->timezone));
    }

    /**
     * A number in the format of the locale (format_number() of the Twig intl extension): 10,000, 10 000, 10.000.
     */
    public function formatNumber(int $number): string
    {
        $formatter = new \NumberFormatter(Container::getInstance()->make('translator')->getLocale(), \NumberFormatter::DECIMAL);

        return $formatter->format($number) ?: (string) $number;
    }

    /**
     * The date alone, in the format of the locale (format_date()).
     */
    public function formatDate(\DateTimeInterface $date, string $format = 'medium'): string
    {
        return $this->formatDateTime($date, $format, 'none');
    }

    /**
     * The time alone, in the format of the locale (format_time()).
     */
    public function formatTime(\DateTimeInterface $date, string $format = 'short'): string
    {
        return $this->formatDateTime($date, 'none', $format);
    }

    /**
     * The URL of the history of a model, of a class or of one of its objects (see AuditViewerUrlGenerator).
     *
     * @param class-string|Model                                    $entity
     * @param array<string, null|bool|float|int|string|\Stringable> $filters
     */
    public function entityUrl(Model|string $entity, int|string|\Stringable|null $id = null, array $filters = [], bool $absolute = false): ?string
    {
        return $this->urlGenerator->generateEntityUrl($entity, $id, $filters, $absolute);
    }

    public function transactionUrl(?string $transactionId, bool $absolute = false, ?string $root = null): ?string
    {
        return $this->urlGenerator->generateTransactionUrl($transactionId, $absolute, $root);
    }

    public function userUrl(int|string|null $userId, bool $absolute = false): ?string
    {
        return $this->urlGenerator->generateUserUrl($userId, $absolute);
    }

    private function toPhrase(Fragment|HistoryItem|Phrase $phrase): Phrase
    {
        return match (true) {
            $phrase instanceof Phrase => $phrase,
            $phrase instanceof Fragment => new Phrase([$phrase], $phrase->icon),
            default => $this->phraser->phrase($phrase),
        };
    }
}
