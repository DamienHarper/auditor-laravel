<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Viewer;

use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use Illuminate\Cache\Repository;
use Illuminate\Cache\TaggableStore;

/**
 * Provides activity graph data for audited entities, and holds the cache of the viewer ("viewer.cache" option): its
 * action counts and filter lists are cached with the graph disabled ($enabled false) too.
 */
final readonly class ActivityGraphProvider
{
    public const string CACHE_TAG = 'dh_auditor.activity';

    private const string CACHE_KEY_PREFIX = 'dh_auditor.activity.v4.';

    private const string ACTION_COUNT_CACHE_KEY_PREFIX = 'dh_auditor.actions.v2.';

    private const string FILTER_OPTIONS_CACHE_KEY_PREFIX = 'dh_auditor.filter_options.v1.';

    private const string FILTERED_ACTION_COUNT_CACHE_KEY_PREFIX = 'dh_auditor.filtered_actions.v1.';

    /**
     * Generation of the filtered counts of an entity, part of their keys: clearCache() forgets it, which leaves the
     * counts of the previous generation unread until they expire, on any store.
     */
    private const string FILTERED_ACTION_COUNT_GENERATION_KEY_PREFIX = 'dh_auditor.filtered_actions_generation.v1.';

    /**
     * @param null|Repository $cache the cache store of the "viewer.cache.store" option, null when the cache is off
     */
    public function __construct(
        public private(set) int $days,
        public private(set) string $layout,
        private int $cacheTtl,
        private ?Repository $cache = null,
        public private(set) bool $enabled = true,
        private ?DatabaseIdentifier $databaseIdentifier = null,
    ) {}

    /**
     * Get activity data for an entity.
     *
     * @return array<int> Array of N values (0-100) representing normalized activity
     */
    public function getActivityData(string $entity, Reader $reader): array
    {
        return $this->getActivityDataWithRaw($entity, $reader)['normalized'];
    }

    /**
     * Get activity data for an entity with both normalized and raw values.
     *
     * @return array{normalized: array<int>, raw: array<int>, dates: list<string>} Values and their calendar dates
     */
    public function getActivityDataWithRaw(string $entity, Reader $reader): array
    {
        /** @var Configuration $configuration */
        $configuration = $reader->getProvider()->getConfiguration();
        if (null !== $configuration->getReadScope()) {
            // a read scope depends on the reader (a tenant…): its counts are not shared through the cache
            return $this->computeActivityData($entity, $reader);
        }

        // cached data of another number of days, or that no longer ends today (a day went by, the timezone changed),
        // is computed again
        $today = new \DateTimeImmutable('today', new \DateTimeZone($reader->getProvider()->getAuditor()->getConfiguration()->timezone))->format('Y-m-d');
        $valid = fn (mixed $data): bool => \is_array($data)
            && isset($data['normalized'], $data['raw'], $data['dates'])
            && \is_array($data['dates'])
            && \count($data['dates']) === $this->days
            && end($data['dates']) === $today;

        return $this->rememberPerDatabase(self::CACHE_KEY_PREFIX, $entity, [$entity], fn (): array => $this->computeActivityData($entity, $reader), $valid);
    }

    /**
     * Number of actions of an entity, as its entity stream counts them, kept in the activity cache (same lifetime and
     * tag) when it is enabled.
     *
     * @param \Closure(): int $count
     */
    public function getActionCount(string $entity, \Closure $count): int
    {
        return $this->rememberPerDatabase(self::ACTION_COUNT_CACHE_KEY_PREFIX, $entity, [$entity], $count, \is_int(...));
    }

    /**
     * Number of actions of the entity stream of an entity with filters (non-empty values only, any order), kept in the
     * activity cache when it is enabled and cleared with the entity by clearCache().
     *
     * @param array<string, mixed> $filters
     * @param \Closure(): int      $count
     */
    public function getFilteredActionCount(string $entity, array $filters, \Closure $count): int
    {
        ksort($filters);
        // a generation belongs to one database, and so do the counts whose key holds it
        $generation = $this->rememberPerDatabase(self::FILTERED_ACTION_COUNT_GENERATION_KEY_PREFIX, $entity, [$entity], static fn (): string => bin2hex(random_bytes(8)), \is_string(...));

        return $this->remember(self::FILTERED_ACTION_COUNT_CACHE_KEY_PREFIX.md5($entity.'#'.$generation.'?'.http_build_query($filters)), $count, \is_int(...));
    }

    /**
     * Filter options of the entity stream of an entity (types, users and changed fields), kept in the activity cache
     * when it is enabled.
     *
     * @template T of array
     *
     * @param \Closure(): T $compute
     *
     * @return T
     */
    public function getFilterOptions(string $entity, \Closure $compute): array
    {
        return $this->rememberPerDatabase(self::FILTER_OPTIONS_CACHE_KEY_PREFIX, $entity, [$entity], $compute, \is_array(...));
    }

    /**
     * Same as remember(), one value per database: the key is made of the prefix, the subject and the databases the
     * entries of the entities are read from. Whatever is computed from audit entries goes through it.
     *
     * @template T
     *
     * @param list<string>               $entities
     * @param \Closure(): T              $compute
     * @param null|\Closure(mixed): bool $valid
     *
     * @return T
     */
    public function rememberPerDatabase(string $prefix, string $subject, array $entities, \Closure $compute, ?\Closure $valid = null): mixed
    {
        // the database is not asked for its name when nothing is cached
        return $this->isCacheAvailable() ? $this->remember($this->getCacheKey($prefix, $subject, $entities), $compute, $valid) : $compute();
    }

    /**
     * Computes a value, or reads it from the activity cache (same lifetime and tag) when it is enabled. A cached value
     * that $valid rejects (written by another version, another shape) is computed again.
     *
     * @template T
     *
     * @param \Closure(): T              $compute
     * @param null|\Closure(mixed): bool $valid
     *
     * @return T
     */
    public function remember(string $key, \Closure $compute, ?\Closure $valid = null): mixed
    {
        if (!$this->cache instanceof Repository) {
            return $compute();
        }

        $cache = $this->taggedCache();
        $value = $cache->get($key);
        if (null !== $value && (!$valid instanceof \Closure || $valid($value))) {
            return $value;
        }

        $value = $compute();
        $cache->put($key, $value, $this->cacheTtl);

        return $value;
    }

    /**
     * Clear the cache of the viewer.
     *
     * For one entity: its graph, its action count, its filter options and its filtered counts, for the current database.
     * The authors of the histories (ObjectHistory::authors()) are only cleared with the whole cache (store with tags),
     * that of every database.
     *
     * @param null|string $entity Clear cache for a specific entity, or all if null
     *
     * @return bool True if cache was cleared successfully
     */
    public function clearCache(?string $entity = null): bool
    {
        if (!$this->cache instanceof Repository) {
            return false;
        }

        if (null !== $entity) {
            $cache = $this->taggedCache();
            $cache->forget($this->getCacheKey(self::CACHE_KEY_PREFIX, $entity, [$entity]));
            $cache->forget($this->getCacheKey(self::ACTION_COUNT_CACHE_KEY_PREFIX, $entity, [$entity]));
            $cache->forget($this->getCacheKey(self::FILTER_OPTIONS_CACHE_KEY_PREFIX, $entity, [$entity]));
            // a new generation of filtered counts
            $cache->forget($this->getCacheKey(self::FILTERED_ACTION_COUNT_GENERATION_KEY_PREFIX, $entity, [$entity]));

            return true;
        }

        if ($this->cache->getStore() instanceof TaggableStore) {
            return $this->cache->tags([self::CACHE_TAG])->flush();
        }

        // Cannot clear all without tags support
        return false;
    }

    /**
     * Check if cache is available and enabled.
     */
    public function isCacheAvailable(): bool
    {
        return $this->cache instanceof Repository;
    }

    /**
     * The cache, tagged when its store supports tags.
     */
    private function taggedCache(): Repository
    {
        \assert($this->cache instanceof Repository);

        return $this->cache->getStore() instanceof TaggableStore ? $this->cache->tags([self::CACHE_TAG]) : $this->cache;
    }

    /**
     * @param list<string> $entities
     */
    private function getCacheKey(string $prefix, string $subject, array $entities): string
    {
        $database = $this->databaseIdentifier instanceof DatabaseIdentifier ? '@'.$this->databaseIdentifier->identify($entities) : '';

        return $prefix.md5($subject.$database);
    }

    /**
     * Compute activity data from the database: the number of actions (transactions) of each day, as the entity stream
     * of that day counts them (its entity alone in a single-table inheritance, in the read scope when there is one).
     *
     * @return array{normalized: array<int>, raw: array<int>, dates: list<string>} Values and their calendar dates
     */
    private function computeActivityData(string $entity, Reader $reader): array
    {
        $timezone = $reader->getProvider()->getAuditor()->getConfiguration()->timezone;
        $today = new \DateTimeImmutable('today', new \DateTimeZone($timezone));
        $minDate = $today->modify(\sprintf('-%d days', $this->days - 1));

        $countsByDate = $reader->createQuery($entity, ['page_size' => null])
            ->addFilter(new DateRangeFilter(Query::CREATED_AT, $minDate))
            ->countTransactionsByDay()
        ;

        // Generate raw values for the last N days
        $raw = [];
        $dates = [];
        $max = 0;
        for ($i = $this->days - 1; $i >= 0; --$i) {
            $date = $today->modify(\sprintf('-%d days', $i))->format('Y-m-d');
            $dates[] = $date;
            $count = $countsByDate[$date] ?? 0;
            $raw[] = $count;
            $max = max($max, $count);
        }

        // Normalize to 0-100
        $normalized = $raw;
        if ($max > 0) {
            $normalized = array_map(static fn (int $v): int => (int) round(($v / $max) * 100), $raw);
        }

        return [
            'normalized' => $normalized,
            'raw' => $raw,
            'dates' => $dates,
        ];
    }
}
