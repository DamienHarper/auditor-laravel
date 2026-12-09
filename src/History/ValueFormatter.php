<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\History;

use Illuminate\Database\Eloquent\Model;
use Symfony\Contracts\Translation\LocaleAwareInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Formats the raw values of audit diffs for a reader.
 *
 * Diffs hold the attributes as the database stores them: the cast of the attribute tells how to read them back. An enum
 * gives its label when it implements TranslatableInterface (its value otherwise), a date or datetime the format of the
 * locale (medium date, short time), a boolean "yes" or "no", no value "empty". An attribute without cast, or a value
 * that cannot be read as its type, keeps its raw value.
 *
 * @internal used by HistoryPhraser; applications label values with #[DiffLabel] or TranslatableInterface enums
 */
final readonly class ValueFormatter
{
    /**
     * Length of a value in a phrase: longer texts are cut.
     */
    public const int MAX_LENGTH = 80;

    private const array DATE_TYPES = ['date', 'immutable_date'];

    private const array DATETIME_TYPES = ['datetime', 'immutable_datetime', 'custom_datetime', 'immutable_custom_datetime', 'timestamp'];

    private const array BOOLEAN_TYPES = ['bool', 'boolean'];

    public function __construct(private TranslatorInterface $translator) {}

    /**
     * Formats a value of a field. A label written with the value (#[DiffLabel], association summary) wins.
     *
     * @param class-string|string $entity
     */
    public function format(string $entity, string $field, mixed $value, ?string $label = null): string
    {
        if (null !== $label && '' !== $label) {
            return $label;
        }

        if (null === $value || '' === $value) {
            return $this->trans('value.empty');
        }

        if (\is_array($value)) {
            return $this->formatArray($value);
        }

        if (\is_bool($value)) {
            return $this->trans($value ? 'value.yes' : 'value.no');
        }

        $cast = $this->cast($entity, $field);

        return match (true) {
            null === $cast => $this->string($value),
            enum_exists($cast) => $this->formatEnum($cast, $value),
            \in_array($cast, self::BOOLEAN_TYPES, true) => $this->formatBoolean($value),
            \in_array($cast, [...self::DATE_TYPES, ...self::DATETIME_TYPES], true) => $this->formatDate($cast, $value),
            default => $this->string($value),
        };
    }

    /**
     * Kind of value of an attribute: "enum" for an enum, "boolean", "date", "datetime", otherwise its cast ("integer",
     * "array"…); null for an attribute without cast.
     *
     * @param class-string|string $entity
     */
    public function typeOf(string $entity, string $field): ?string
    {
        $cast = $this->cast($entity, $field);

        return match (true) {
            null === $cast => null,
            enum_exists($cast) => 'enum',
            \in_array($cast, self::BOOLEAN_TYPES, true) => 'boolean',
            \in_array($cast, self::DATE_TYPES, true) => 'date',
            \in_array($cast, self::DATETIME_TYPES, true) => 'datetime',
            default => $cast,
        };
    }

    /**
     * Position of an attribute in its model: its place in the fillable attributes, then in the casts. PHP_INT_MAX for
     * another attribute.
     *
     * @param class-string|string $entity
     */
    public function position(string $entity, string $field): int
    {
        $model = $this->model($entity);
        if (!$model instanceof Model) {
            return PHP_INT_MAX;
        }

        $position = array_search($field, array_values(array_unique([...$model->getFillable(), ...array_keys($model->getCasts())])), true);

        return false === $position ? PHP_INT_MAX : $position;
    }

    /**
     * Cuts a text to $max characters, on a word boundary when one is close enough, and puts it on one line.
     */
    public static function truncate(string $text, int $max = self::MAX_LENGTH): string
    {
        $text = mb_trim((string) preg_replace('/\s+/u', ' ', $text));
        if (mb_strlen($text) <= $max) {
            return $text;
        }

        $cut = mb_substr($text, 0, $max - 1);
        $space = mb_strrpos($cut, ' ');
        if (false !== $space && $space >= intdiv($max, 2)) {
            $cut = mb_substr($cut, 0, $space);
        }

        return mb_rtrim($cut).'…';
    }

    /**
     * The cast of an attribute, without its arguments ("datetime:Y-m-d" is "datetime", "decimal:2" is "decimal"): the
     * date attributes of the model (timestamps included) are "datetime".
     *
     * @param class-string|string $entity
     */
    private function cast(string $entity, string $field): ?string
    {
        $model = $this->model($entity);
        if (!$model instanceof Model) {
            return null;
        }

        $cast = $model->getCasts()[$field] ?? null;
        if (\is_string($cast)) {
            $cast = explode(':', $cast, 2)[0];

            // a class cast (an enum, a value object…) keeps the case of its name
            return class_exists($cast) ? $cast : mb_strtolower($cast);
        }

        return \in_array($field, $model->getDates(), true) ? 'datetime' : null;
    }

    /**
     * An instance of the model, without attributes, to read its casts.
     */
    private function model(string $entity): ?Model
    {
        if (!is_a($entity, Model::class, true) || !new \ReflectionClass($entity)->isInstantiable()) {
            return null;
        }

        return new $entity();
    }

    /**
     * @param class-string<\UnitEnum> $enumType
     */
    private function formatEnum(string $enumType, mixed $value): string
    {
        $case = null;
        if (is_subclass_of($enumType, \BackedEnum::class)) {
            // the stored value may not have the type of the enum: an int enum in a bigint column is stored as a string
            $backing = (string) new \ReflectionEnum($enumType)->getBackingType();
            $value = match (true) {
                'int' === $backing && \is_string($value) && 1 === preg_match('/^-?\d+$/', $value) => (int) $value,
                'string' === $backing && \is_int($value) => (string) $value,
                default => $value,
            };

            if (('int' === $backing && \is_int($value)) || ('string' === $backing && \is_string($value))) {
                $case = $enumType::tryFrom($value);
            }
        }

        return match (true) {
            $case instanceof TranslatableInterface => $case->trans($this->translator, $this->locale()),
            null === $case => $this->string($value),
            default => (string) $case->value,
        };
    }

    /**
     * A boolean stored as such, as 0 or 1, or as a word ("true", "f"…); its raw value when it reads as none of them.
     */
    private function formatBoolean(mixed $value): string
    {
        $boolean = \is_string($value) && 1 === mb_strlen($value) ? match (mb_strtolower($value)) {
            't', 'y' => true,
            'f', 'n' => false,
            default => null,
        } : filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        return null === $boolean ? $this->string($value) : $this->trans($boolean ? 'value.yes' : 'value.no');
    }

    /**
     * Reads the date as the database stored it (no connection is needed) and formats it for the locale.
     */
    private function formatDate(string $type, mixed $value): string
    {
        if (!\is_string($value)) {
            return $this->string($value);
        }

        try {
            $date = new \DateTimeImmutable($value);
        } catch (\DateMalformedStringException) {
            return $value;
        }

        $formatter = new \IntlDateFormatter(
            $this->locale(),
            \IntlDateFormatter::MEDIUM,
            \in_array($type, self::DATE_TYPES, true) ? \IntlDateFormatter::NONE : \IntlDateFormatter::SHORT,
            $date->getTimezone(),
        );
        $formatted = $formatter->format($date);

        return false === $formatted ? $this->string($value) : str_replace(["\u{202F}", "\u{A0}"], ' ', $formatted);
    }

    /**
     * @param array<array-key, mixed> $value
     */
    private function formatArray(array $value): string
    {
        if (\is_string($value['label'] ?? null) && '' !== $value['label']) {
            return $value['label'];
        }

        if (\is_string($value['class'] ?? null) && \array_key_exists('id', $value)) {
            $short = mb_strrchr($value['class'], '\\');

            return (false === $short ? $value['class'] : mb_substr($short, 1)).' #'.$this->string($value['id']);
        }

        return $this->json($value);
    }

    private function string(mixed $value): string
    {
        return match (true) {
            \is_string($value) => $value,
            \is_int($value), \is_float($value) => (string) $value,
            \is_bool($value) => $value ? '1' : '0',
            default => $this->json($value),
        };
    }

    private function json(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_INVALID_UTF8_SUBSTITUTE);

        return false === $json ? $this->trans('value.unreadable') : $json;
    }

    private function trans(string $key): string
    {
        return $this->translator->trans($key, [], HistoryPhraser::DOMAIN);
    }

    private function locale(): string
    {
        return $this->translator instanceof LocaleAwareInterface ? $this->translator->getLocale() : \Locale::getDefault();
    }
}
