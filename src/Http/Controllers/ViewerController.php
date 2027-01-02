<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Http\Controllers;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\History\Change;
use DH\Auditor\History\ChangeExtractor;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Model\Entry;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Helper\JsonPlatformHelper;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\DateRangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\NullFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\RangeFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\SimpleFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Filter\TransactionIdFilter;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Query;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Enum\EntitySort;
use DH\AuditorLaravel\Helper\UrlHelper;
use DH\AuditorLaravel\History\HistoryPhraser;
use DH\AuditorLaravel\History\Phrase;
use DH\AuditorLaravel\Viewer\ActionCursor;
use DH\AuditorLaravel\Viewer\ActionNavigator;
use DH\AuditorLaravel\Viewer\ActionReverts;
use DH\AuditorLaravel\Viewer\ActivityGraphProvider;
use DH\AuditorLaravel\Viewer\HistoryFilters;
use DH\AuditorLaravel\Viewer\HistoryRows;
use DH\AuditorLaravel\Viewer\IntegrityStatuses;
use DH\AuditorLaravel\Viewer\ObjectExistence;
use DH\AuditorLaravel\Viewer\ObjectHistory;
use DH\AuditorLaravel\Viewer\Overview;
use DH\AuditorLaravel\Viewer\RevisionComparator;
use DH\AuditorLaravel\Viewer\WholeActions;
use Illuminate\Contracts\View\Factory;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Uid\Ulid;

/**
 * The pages of the audit viewer: overview, history of an object, stream of a model, action (transaction), actions of a
 * user, revisions and their comparison.
 */
final readonly class ViewerController
{
    /**
     * Header sent by viewer.js to load more rows of a list as an HTML fragment.
     */
    public const string FRAGMENT_HEADER = 'X-DH-Auditor-Fragment';

    private const int RECENT_ACTIONS = 10;

    private const int LAST_CHANGES = 8;

    /**
     * Entries listed at most in the details of an action.
     */
    private const int MAX_ACTION_ENTRIES = 200;

    public function __construct(
        private Factory $views,
        private Reader $reader,
        private HistoryPhraser $phraser,
        private ObjectExistence $existence,
        private ?ActivityGraphProvider $activityGraphProvider = null,
        private ?IntegrityStatuses $integrity = null,
        private ?ActionReverts $reverts = null,
    ) {}

    /**
     * Home page: the most recent actions across the audited models, and the models with their number of actions.
     */
    public function index(Request $request, Overview $overview): Response
    {
        $sort = EntitySort::fromQueryParam($request->query->getString('sort'));

        $audited = [];
        foreach ($overview->entities() as $entity => $table) {
            $query = $this->reader->createQuery($entity, ['page_size' => 1]);

            // the latest entry is read through an index; a model without any is not listed
            $latest = $query->execute()[0] ?? null;
            if ($latest instanceof Entry) {
                $audited[$entity] = [
                    'table' => $table,
                    'count' => $overview->actionCount($entity),
                    'latest' => $latest,
                ];
            }
        }

        $activityGraphEnabled = $this->activityGraphProvider instanceof ActivityGraphProvider && $this->activityGraphProvider->enabled;
        if ($activityGraphEnabled) {
            foreach ($audited as $entity => &$data) {
                $activityData = $this->activityGraphProvider->getActivityDataWithRaw($entity, $this->reader);
                $data['activityGraph'] = $activityData['normalized'];
                $data['activityGraphRaw'] = $activityData['raw'];
                $data['activityGraphDates'] = $activityData['dates'];
            }

            unset($data);
        }

        $integrity = $this->integrity?->all() ?? [];

        return $this->render('auditor::audit.audits', [
            'audited' => $this->sortAudited($audited, $sort),
            'activity' => $this->rows($overview->recentActivity(array_keys($audited), self::RECENT_ACTIONS), integrity: $integrity, complete: true),
            'integrity' => $this->integrity?->byTable($integrity) ?? [],
            'sort' => $sort->value,
            'sortOptions' => EntitySort::cases(),
            'activityGraphEnabled' => $activityGraphEnabled,
            'activityGraphDays' => $this->activityGraphProvider instanceof ActivityGraphProvider ? $this->activityGraphProvider->days : 30,
            'activityGraphLayout' => $this->activityGraphProvider instanceof ActivityGraphProvider ? $this->activityGraphProvider->layout : 'bottom',
        ]);
    }

    /**
     * One action (a database transaction): what it did, then every entry it wrote. Opened from the history of an
     * object (?root=FQCN:id) that holds it, it links to the previous and next actions of that history (unfiltered,
     * attached models included, within the latest ActionNavigator::MAX_ENTRIES entries).
     */
    public function transaction(Request $request, ObjectHistory $history, string $hash): Response
    {
        $entries = [];
        $tables = [];

        /** @var array<string, list<Entry>> $audits */
        $audits = $this->reader->getAuditsByTransactionId($hash);
        foreach ($audits as $entity => $entityEntries) {
            $tables[$entity] = $this->reader->getEntityAuditTableName($entity);
            foreach ($entityEntries as $entry) {
                $entries[] = ['entity' => $entity, 'entry' => $entry];
            }
        }

        if ([] === $entries) {
            throw new NotFoundHttpException('Action not found.');
        }

        // in the order they were written
        usort($entries, static fn (array $a, array $b): int => [$a['entry']->createdAt, $a['entity'], $a['entry']->id] <=> [$b['entry']->createdAt, $b['entity'], $b['entry']->id]);

        $item = new HistoryItem($hash, array_reverse(array_column($entries, 'entry')));

        // the history the action was opened from, kept when the reader may view it and the action is part of it
        $root = $this->parseRoot($request);
        $neighbours = ['newer' => null, 'older' => null, 'found' => false];
        if (null !== $root) {
            try {
                $neighbours = ActionNavigator::neighbours($history->query($root['class'], $root['id'], new HistoryFilters())->iterate(), $hash);
            } catch (AccessDeniedException) {
                $neighbours['found'] = false;
            }

            if (!$neighbours['found']) {
                $root = null;
            }
        }

        // the page of an action shows no Sealed mark: no integrity status read
        $rows = $this->rows([$item], null === $root ? null : [$root['class'], $root['id']], sealed: false);
        if (null !== $root) {
            $rows[0]['phrase'] = $this->phraser->focus($rows[0]['phrase'], $root['class'], $root['id']);
        }

        return $this->render('auditor::audit.transaction', [
            'hash' => $hash,
            'row' => $rows[0],
            'entries' => \array_slice($entries, 0, self::MAX_ACTION_ENTRIES),
            'entryCount' => \count($entries),
            'tables' => $tables,
            'objects' => \count(array_unique(\array_map(static fn (array $e): string => $e['entity'].'#'.$e['entry']->objectId, $entries))),
            'ulidDate' => $this->ulidDate($hash)?->setTimezone($this->timezone()),
            'root' => $root,
            'neighbours' => $neighbours,
            'canRevert' => $this->reverts instanceof ActionReverts && $this->reverts->isGranted() && $this->reverts->isRevertible($hash, $audits),
        ]);
    }

    /**
     * Everything a user did, across every audited model the reader may view (the others are skipped), told as actions,
     * page_size actions per page. The user is identified by the blame_id column.
     */
    public function user(Request $request, string $id): Response
    {
        $page = max(1, $request->query->getInt('page', 1));
        $filters = HistoryFilters::fromRequest($request);
        // the details of an action of the list, loaded when they are opened
        $details = $this->detailsOf($request);

        $configuration = $this->configuration();
        $pageSize = $configuration->getViewerPageSize();
        $timezone = $this->timezone();

        /** @var array<string, Query> $queries */
        $queries = [];
        $entities = [];
        $viewable = [];

        /** @var list<array{entity: string, entry: Entry}> $latestRows */
        $latestRows = [];
        foreach (array_keys($configuration->getEntities()) as $entity) {
            $entity = (string) $entity;
            if (!$this->reader->getProvider()->hasAuditTable($entity)) {
                continue;
            }

            try {
                $query = $this->reader->createQuery($entity, array_filter(['blame_id' => $id, 'page_size' => null, 'type' => $filters->what], static fn (mixed $value): bool => null !== $value));
            } catch (AccessDeniedException) {
                continue;
            }

            $viewable[] = $entity;
            if (null !== $filters->days) {
                $query->addFilter(new DateRangeFilter(Query::CREATED_AT, new \DateTimeImmutable('today', $timezone)->modify(\sprintf('-%d days', $filters->days - 1))));
            }

            if (null !== $details) {
                // the details of an action: the models the user has no entry of read nothing
                if (null === $filters->entity || $filters->entity === $entity) {
                    $queries[$entity] = $query;
                }

                continue;
            }

            $latest = (clone $query)->limit(1)->execute()[0] ?? null;
            if ($latest instanceof Entry) {
                $entities[] = $entity;
                if (null === $filters->entity || $filters->entity === $entity) {
                    $queries[$entity] = $query;
                    $latestRows[] = ['entity' => $entity, 'entry' => $latest];
                }
            }
        }

        if (null !== $filters->entity && !\in_array($filters->entity, $viewable, true)) {
            throw new BadRequestHttpException(\sprintf('Unknown entity "%s".', $filters->entity));
        }

        if (null !== $details) {
            $rows = [];
            foreach ($queries as $entity => $query) {
                foreach ($query->transactionEntries([$details], WholeActions::MAX_ENTRIES) as $entry) {
                    $rows[] = ['entity' => $entity, 'entry' => $entry];
                }
            }

            usort($rows, WholeActions::compare(...));

            return $this->renderDetails($details, \array_slice(array_column($rows, 'entry'), 0, WholeActions::MAX_ENTRIES), null);
        }

        $actionCount = Query::countTransactionsOf(array_values($queries));
        $page = min($page, max(1, (int) ceil($actionCount / $pageSize)));
        $pageEntries = array_column(WholeActions::page($queries, $pageSize, ($page - 1) * $pageSize), 'entry');

        // the most recent entry of the user tells their latest name and guard
        usort($latestRows, WholeActions::compare(...));

        $parameters = [
            'id' => $id,
            'latest' => $latestRows[0]['entry'] ?? null,
            'rows' => $this->rows(HistoryGrouper::byTransaction($pageEntries)),
            'actionCount' => $actionCount,
            'entities' => $entities,
            'filters' => $filters,
            'periods' => HistoryFilters::PERIODS,
            'types' => TransactionType::cases(),
            // only the filters of this page
            'more' => ($page * $pageSize) < $actionCount ? ['page' => $page + 1] + array_intersect_key($filters->toQuery(), ['on' => true, 'what' => true, 'when' => true]) : null,
            'moreRoute' => 'auditor.user',
            'moreRouteParameters' => ['id' => $id],
            'detailsRoute' => 'auditor.user',
            'detailsRouteParameters' => ['id' => $id] + array_intersect_key($filters->toQuery(), ['on' => true, 'what' => true, 'when' => true]),
        ];

        return $this->isFragment($request)
            ? $this->render('auditor::history.actions', $parameters + ['continued' => $request->query->getString('day'), 'showAuthor' => false])
            : $this->render('auditor::audit.user', $parameters);
    }

    /**
     * With an id, the history of an object and of the models attached to it, one page of actions at a time; without
     * id, the audit stream of a whole model.
     */
    public function entity(Request $request, ObjectHistory $history, string $entity, ?string $id = null): Response
    {
        $entity = UrlHelper::paramToNamespace($entity);
        if (!$this->isBrowsable($entity)) {
            throw new NotFoundHttpException('Not Found');
        }

        if (null !== $id && '' !== $id) {
            return $this->objectHistory($request, $history, $entity, $id);
        }

        $after = $request->query->getString('after');

        $typeFilter = $request->query->getString('type');
        $userFilter = $request->query->getString('user');
        $dateFromFilter = $request->query->getString('date_from');
        $dateToFilter = $request->query->getString('date_to');
        $fieldFilter = $request->query->getString('field');
        $filters = [
            'type' => $typeFilter,
            'user' => $userFilter,
            'date_from' => $dateFromFilter,
            'date_to' => $dateToFilter,
            'field' => $fieldFilter,
        ];

        try {
            $pageSize = $this->configuration()->getViewerPageSize();

            // the page is read by actions, not by entries
            $queryOptions = ['page_size' => null];
            if ('' !== $typeFilter) {
                $queryOptions['type'] = $typeFilter;
            }

            $isAnonymousFilter = HistoryFilters::ANONYMOUS === $userFilter;
            if ('' !== $userFilter && !$isAnonymousFilter) {
                $queryOptions['blame_id'] = $userFilter;
            }

            if ('' !== $fieldFilter) {
                $queryOptions['changed_field'] = $fieldFilter;
            }

            try {
                $query = $this->reader->createQuery($entity, $queryOptions);
            } catch (InvalidArgumentException $e) {
                throw new BadRequestHttpException($e->getMessage(), $e);
            }

            $timezone = $this->timezone();
            $dateFrom = $this->parseDateFilter($dateFromFilter, $timezone);
            $dateTo = $this->parseDateFilter($dateToFilter, $timezone);
            if ($dateFrom instanceof \DateTimeImmutable && $dateTo instanceof \DateTimeImmutable && $dateFrom > $dateTo) {
                throw new BadRequestHttpException('The start date must not be later than the end date.');
            }

            if ($dateFrom instanceof \DateTimeImmutable || $dateTo instanceof \DateTimeImmutable) {
                // the end date is inclusive: up to the start of the next day, as the filter compares the dates to the
                // second while created_at holds microseconds (23:59:59 would leave out 23:59:59.4)
                $query->addFilter(new DateRangeFilter(Query::CREATED_AT, $dateFrom, $dateTo?->modify('+1 day')));
            }

            if ($isAnonymousFilter) {
                $query->addFilter(new NullFilter(Query::USER_ID));
            }

            // the details of an action of the list, loaded when they are opened: neither filter options nor count
            $details = $this->detailsOf($request);
            if (null !== $details) {
                return $this->renderDetails($details, $query->transactionEntries([$details], WholeActions::MAX_ENTRIES), null);
            }

            $cache = $this->sharedCache();
            $computeFilterOptions = fn (): array => $this->getFilterOptions($entity);
            $filterOptions = $cache instanceof ActivityGraphProvider ? $cache->getFilterOptions($entity, $computeFilterOptions) : $computeFilterOptions();
            // the options as read, before a field that is no longer an attribute is added below
            $knownFilterOptions = $filterOptions;

            if (isset($queryOptions['changed_field'])) {
                if ([] === $filterOptions['fields']) {
                    throw new BadRequestHttpException('Filtering on a changed field is not available for this audit table.');
                }

                // keep a field that is no longer an attribute (renamed, removed) selectable
                if (!\in_array($queryOptions['changed_field'], $filterOptions['fields'], true)) {
                    $filterOptions['fields'][] = $queryOptions['changed_field'];
                    sort($filterOptions['fields']);
                }
            }

            // One more action than the page tells whether there are older ones: no count, no offset, so that a page
            // costs the same at any depth
            try {
                $transactions = '' === $after
                    ? $query->transactions($pageSize + 1)
                    : $query->transactionsAfter(ActionCursor::decode($after, $query), $pageSize + 1);
            } catch (InvalidArgumentException $e) {
                throw new BadRequestHttpException($e->getMessage(), $e);
            }

            $hasMore = \count($transactions) > $pageSize;
            $transactions = \array_slice($transactions, 0, $pageSize);

            // the actions of the page, whole
            $pageEntries = array_column(WholeActions::read([$entity => $query], $transactions), 'entry');
            $last = [] === $transactions ? null : $transactions[\count($transactions) - 1];
            $activeFilters = array_filter($filters, static fn (string $value): bool => '' !== $value);
            // read once, for the panel and the marks of the actions
            $status = $this->integrity?->of($entity);
            $parameters = [
                'entity' => $entity,
                'rows' => $this->rows(HistoryGrouper::byTransaction($pageEntries), integrity: [$entity => $status]),
                'more' => $hasMore && null !== $last ? ['after' => ActionCursor::encode($last)] + $activeFilters : null,
                'moreRoute' => 'auditor.entity',
                'moreRouteParameters' => ['entity' => UrlHelper::namespaceToParam($entity)],
                'detailsRoute' => 'auditor.entity',
                'detailsRouteParameters' => ['entity' => UrlHelper::namespaceToParam($entity)] + $activeFilters,
            ];

            if ($this->isFragment($request)) {
                return $this->render('auditor::history.actions', $parameters + ['continued' => $request->query->getString('day')]);
            }

            $actionCount = $this->countStreamActions($entity, $query, $activeFilters, $knownFilterOptions);
        } catch (AccessDeniedException) {
            throw new AccessDeniedHttpException('Access Denied.');
        }

        return $this->render('auditor::audit.entity', $parameters + [
            // a status is only read with the service
            'integrity' => $status instanceof IntegrityStatus ? ['status' => $status, 'late' => $this->integrity->isLate($status)] : null,
            'actionCount' => $actionCount,
            'paginator' => $this->streamPager($actionCount, $pageSize, $hasMore),
            'filters' => $filters,
            'filterOptions' => $filterOptions,
        ]);
    }

    /**
     * Lists the revisions of an audited object so that two of them can be compared: the first one picked becomes the
     * baseline (?selected=), picking a second one opens the comparison.
     */
    public function revisions(Request $request, string $entity, string $id): Response
    {
        $entity = UrlHelper::paramToNamespace($entity);
        if (!$this->isBrowsable($entity)) {
            throw new NotFoundHttpException('Not Found');
        }

        $page = max(1, $request->query->getInt('page', 1));
        $selectedId = $this->parseRevisionId($request, 'selected');

        try {
            $pageSize = $this->configuration()->getViewerPageSize();
            $query = $this->reader->createQuery($entity, ['object_id' => $id, 'page' => $page, 'page_size' => $pageSize]);
            $pager = $this->reader->paginate($query, $page, $pageSize);

            $selected = null;
            if (null !== $selectedId) {
                $selected = $this->createRevisionQuery($entity, $id)
                    ->addFilter(new SimpleFilter(Query::ID, $selectedId))
                    ->execute()[0] ?? null
                ;

                // the baseline must be a revision of this very object
                if (null === $selected) {
                    throw new NotFoundHttpException('Revision not found.');
                }
            }
        } catch (AccessDeniedException) {
            throw new AccessDeniedHttpException('Access Denied.');
        }

        return $this->render('auditor::audit.revisions', [
            'entity' => $entity,
            'id' => $id,
            'paginator' => $pager,
            'selected' => $selected,
        ]);
    }

    /**
     * Shows what changed on an audited object between two of its revisions. Only the entries recorded between the two
     * revisions are loaded and composed (see RevisionComparator): the result stays exact when older entries have been
     * purged.
     */
    public function compare(Request $request, string $entity, string $id): Response
    {
        $entity = UrlHelper::paramToNamespace($entity);
        if (!$this->isBrowsable($entity)) {
            throw new NotFoundHttpException('Not Found');
        }

        $fromId = $this->parseRevisionId($request, 'from');
        $toId = $this->parseRevisionId($request, 'to');
        if (null === $fromId || null === $toId) {
            throw new BadRequestHttpException('Both "from" and "to" revisions are required.');
        }

        // always compare in chronological order, whichever revision was picked first
        [$fromId, $toId] = [min($fromId, $toId), max($fromId, $toId)];

        try {
            // audit entry ids grow with time within an audit table: they give the chronological order
            $range = array_values($this->createRevisionQuery($entity, $id)
                ->addFilter(new RangeFilter(Query::ID, $fromId, $toId))
                ->execute());
            $before = $this->createRevisionQuery($entity, $id, 'DESC')
                ->addFilter(new RangeFilter(Query::ID, null, $fromId - 1))
                ->limit(1)
                ->execute()[0] ?? null
            ;
            $after = $this->createRevisionQuery($entity, $id)
                ->addFilter(new RangeFilter(Query::ID, $toId + 1))
                ->limit(1)
                ->execute()[0] ?? null
            ;
        } catch (AccessDeniedException) {
            throw new AccessDeniedHttpException('Access Denied.');
        }

        $from = $range[0] ?? null;
        $to = [] === $range ? null : $range[\count($range) - 1];

        // both revisions must exist and belong to this very object
        if (null === $from || null === $to || $from->id !== $fromId || $to->id !== $toId) {
            throw new NotFoundHttpException('Revision not found.');
        }

        $count = \count($range);

        // "previous" and "next" shift both revisions by one, so users can step through history
        $previous = null === $before ? null : [
            'from' => $before->id,
            'to' => $count > 1 ? $range[$count - 2]->id : $before->id,
        ];
        $next = null === $after ? null : [
            'from' => $count > 1 ? $range[1]->id : $after->id,
            'to' => $after->id,
        ];

        return $this->render('auditor::audit.compare', [
            'entity' => $entity,
            'id' => $id,
            'from' => $from,
            'to' => $to,
            'comparison' => new RevisionComparator()->compare(\array_slice($range, 1)),
            'previous' => $previous,
            'next' => $next,
        ]);
    }

    /**
     * History of an object and of the models attached to it.
     */
    private function objectHistory(Request $request, ObjectHistory $history, string $entity, string $id): Response
    {
        $filters = HistoryFilters::fromRequest($request);
        $after = '' === $request->query->getString('after') ? null : $request->query->getString('after');

        try {
            // the details of an action of the history, loaded when they are opened
            $details = $this->detailsOf($request);
            if (null !== $details) {
                // by transaction_id, or the transaction_hash of the legacy entries of an upgraded table
                $entries = $history->query($entity, $id, $filters, $this->timezone())->addFilter(new TransactionIdFilter($details))->fetch(WholeActions::MAX_ENTRIES)->entries;

                return $this->renderDetails($details, $entries, $entity.':'.$id);
            }

            $page = $history->page($entity, $id, $filters, $after, $this->configuration()->getViewerPageSize(), $this->timezone());
        } catch (AccessDeniedException) {
            throw new AccessDeniedHttpException('Access Denied.');
        } catch (InvalidArgumentException $e) {
            // a cursor or a field of the query string; anything else is an error of the application or its configuration
            if (null === $after && null === $filters->field) {
                throw $e;
            }

            throw new BadRequestHttpException($e->getMessage(), $e);
        }

        $parameters = [
            'entity' => $entity,
            'id' => $id,
            'filters' => $filters,
            'rows' => $this->rows($page->group(), [$entity, $id]),
            'more' => $page->hasMore && null !== $page->lastCursor ? ['after' => $page->lastCursor] + $filters->toQuery() : null,
            'moreRoute' => 'auditor.entity',
            'moreRouteParameters' => ['entity' => UrlHelper::namespaceToParam($entity), 'id' => $id],
            'detailsRoute' => 'auditor.entity',
            'detailsRouteParameters' => ['entity' => UrlHelper::namespaceToParam($entity), 'id' => $id] + $filters->toQuery(),
            'root' => $entity.':'.$id,
        ];

        if ($this->isFragment($request)) {
            return $this->render('auditor::history.actions', $parameters + ['continued' => $request->query->getString('day')]);
        }

        $fields = $this->getAuditedFields($entity);
        $creation = $history->creation($entity, $id);

        $lastChanges = array_filter($this->reader->getLastChanges($entity, $id, $fields), static fn (?Change $change): bool => $change instanceof Change);
        uasort($lastChanges, static fn (Change $a, Change $b): int => [$b->entry->createdAt, $b->entry->id] <=> [$a->entry->createdAt, $a->entry->id]);

        $latestOwn = array_find($page->entries, static fn (Entry $entry): bool => ChangeExtractor::entityOf($entry) === $entity && $entry->objectId === $id);
        $label = ($latestOwn ?? $creation)?->getDiffSource()['label'] ?? null;
        // the provider labels an object without label resolver by its class and id
        if ($entity.'#'.$id === $label) {
            $label = null;
        }

        return $this->render('auditor::audit.object', $parameters + [
            'label' => \is_string($label) ? $label : null,
            'creation' => $creation,
            'creationItem' => $creation instanceof Entry ? new HistoryItem((string) $creation->transactionId, [$creation]) : null,
            'actionCount' => $history->countActions($entity, $id, $filters->attached),
            'entryCount' => $history->count($entity, $id, $filters->attached),
            'authors' => $history->authors($entity, $id, $filters->attached),
            'fields' => JsonPlatformHelper::isJsonSearchSupported($this->connection($entity)) ? $fields : [],
            'types' => TransactionType::cases(),
            'origins' => $this->origins(),
            'periods' => HistoryFilters::PERIODS,
            'hasAttached' => $history->hasAttached(),
            'lastChanges' => \array_slice($lastChanges, 0, self::LAST_CHANGES, true),
            'tables' => $history->tables($entity, $filters->attached),
        ]);
    }

    /**
     * The origins a change may have in a Laravel application: queued jobs are told by the "queue" blame context, which
     * the core counts as the system (BlameOrigin knows the "messenger" context of Symfony only).
     *
     * @return list<BlameOrigin>
     */
    private function origins(): array
    {
        return array_values(array_filter(BlameOrigin::cases(), static fn (BlameOrigin $origin): bool => BlameOrigin::Messenger !== $origin));
    }

    /**
     * Phrases of the actions of a page, the objects they name checked for deletion in one query per class, and when the
     * last seal covering each action was made (see IntegrityStatuses::sealedAt()).
     *
     * @param list<HistoryItem>                $items
     * @param null|array{0: string, 1: string} $root      class and id of the history the actions are shown in
     * @param array<string, ?IntegrityStatus>  $integrity statuses already read (null: none): those of the other models of the actions are read
     * @param bool                             $sealed    whether the Sealed marks are wanted (false: no status read)
     * @param bool                             $complete  whether $integrity holds every status there is (none read)
     *
     * @return list<array{item: HistoryItem, phrase: Phrase, context: ?Phrase, sealed: ?\DateTimeImmutable}>
     */
    private function rows(array $items, ?array $root = null, array $integrity = [], bool $sealed = true, bool $complete = false): array
    {
        $rows = new HistoryRows($this->phraser, $this->existence)->build($items, $root);
        $statuses = $this->integrity;
        $integrity = $sealed && $statuses instanceof IntegrityStatuses ? $statuses->ofItems($items, $integrity, $complete) : [];

        return \array_map(static fn (array $row): array => $row + ['sealed' => [] === $integrity ? null : $statuses->sealedAt($row['item'], $integrity)], $rows);
    }

    /**
     * The history an action was opened from: ?root=FQCN:id.
     *
     * @return null|array{class: string, id: string, param: string}
     */
    private function parseRoot(Request $request): ?array
    {
        $root = $request->query->getString('root');
        // a class name holds no colon, an identifier may
        $separator = mb_strpos($root, ':');
        if (false === $separator) {
            return null;
        }

        $class = mb_substr($root, 0, $separator);
        $id = mb_substr($root, $separator + 1);

        return '' !== $id && $this->isBrowsable($class) ? ['class' => $class, 'id' => $id, 'param' => $root] : null;
    }

    /**
     * Date of a ULID transaction id, or null for a legacy (SHA1) one.
     */
    private function ulidDate(string $transactionId): ?\DateTimeImmutable
    {
        return Ulid::isValid($transactionId, Ulid::FORMAT_BASE_32) ? Ulid::fromString($transactionId)->getDateTime() : null;
    }

    /**
     * Pager of the model stream, in the shape of Reader::paginate() (without results), kept for the views that override
     * the page: the stream is read by cursor ("older actions"), so there is a single page and no page links.
     *
     * @return array{currentPage: int, hasPreviousPage: bool, hasNextPage: bool, previousPage: ?int, nextPage: ?int, numPages: int, haveToPaginate: bool, numResults: int, pageSize: int}
     */
    private function streamPager(int $actionCount, int $pageSize, bool $hasMore): array
    {
        return [
            'currentPage' => 1,
            'hasPreviousPage' => false,
            'hasNextPage' => $hasMore,
            'previousPage' => null,
            'nextPage' => null,
            'numPages' => max(1, (int) ceil($actionCount / $pageSize)),
            'haveToPaginate' => false,
            'numResults' => $actionCount,
            'pageSize' => $pageSize,
        ];
    }

    /**
     * Number of actions of the model stream, for its header: a pass over the matching audit entries, kept in the
     * activity cache. Without filters, the count of the home page is shared; with filters, it is cached only when every
     * type, user and field asked for is one of the filter options and no period is set, so that free values do not fill
     * the cache with keys.
     *
     * @param array<string, string>                                                                                              $filters       non-empty values only
     * @param array{types: list<string>, users: list<array{id: string, name: string}>, hasAnonymous: bool, fields: list<string>} $filterOptions
     */
    private function countStreamActions(string $entity, Query $query, array $filters, array $filterOptions): int
    {
        $count = static fn (): int => $query->countTransactions();
        $cache = $this->sharedCache();
        if (!$cache instanceof ActivityGraphProvider) {
            return $count();
        }

        if ([] === $filters) {
            return $cache->getActionCount($entity, $count);
        }

        // a period keeps the count short, and its dates are free values
        if (isset($filters['date_from']) || isset($filters['date_to'])) {
            return $count();
        }

        $users = array_column($filterOptions['users'], 'id');
        if ($filterOptions['hasAnonymous']) {
            $users[] = HistoryFilters::ANONYMOUS;
        }

        $known = (!isset($filters['type']) || \in_array($filters['type'], $filterOptions['types'], true))
            && (!isset($filters['user']) || \in_array($filters['user'], $users, true))
            && (!isset($filters['field']) || \in_array($filters['field'], $filterOptions['fields'], true));

        return $known ? $cache->getFilteredActionCount($entity, $filters, $count) : $count();
    }

    /**
     * The cache of the viewer, when it shares its values between readers: off without the activity graph provider, and
     * under a read scope, which makes them depend on the reader.
     */
    private function sharedCache(): ?ActivityGraphProvider
    {
        return null === $this->configuration()->getReadScope() ? $this->activityGraphProvider : null;
    }

    /**
     * Transaction id of the action whose details a fragment request asks for (?details=, sent by viewer.js when the
     * details of a row are opened), or null.
     */
    private function detailsOf(Request $request): ?string
    {
        $details = $request->query->getString('details');

        return $this->isFragment($request) && '' !== $details ? $details : null;
    }

    /**
     * The details of an action, its entries read with the filters of the list it is shown in, as an HTML fragment.
     *
     * @param list<Entry> $entries most recent first
     */
    private function renderDetails(string $transactionId, array $entries, ?string $root): Response
    {
        if ([] === $entries) {
            throw new NotFoundHttpException('Action not found.');
        }

        return $this->render('auditor::history.details', ['item' => new HistoryItem($transactionId, $entries), 'root' => $root]);
    }

    /**
     * Tells whether the request asks only for more rows of a list ("show older actions").
     */
    private function isFragment(Request $request): bool
    {
        return $request->headers->has(self::FRAGMENT_HEADER);
    }

    private function timezone(): \DateTimeZone
    {
        return new \DateTimeZone($this->reader->getProvider()->getAuditor()->getConfiguration()->timezone);
    }

    private function configuration(): Configuration
    {
        $configuration = $this->reader->getProvider()->getConfiguration();
        \assert($configuration instanceof Configuration);

        return $configuration;
    }

    private function connection(string $entity): Connection
    {
        return $this->reader->getProvider()->getStorageServiceForEntity($entity)->getConnection();
    }

    private function parseDateFilter(string $value, \DateTimeZone $timezone): ?\DateTimeImmutable
    {
        if ('' === $value) {
            return null;
        }

        if (1 !== preg_match('/^\d{4}-\d{2}-\d{2}$/D', $value)) {
            throw new BadRequestHttpException('Dates must use the YYYY-MM-DD format.');
        }

        $date = \DateTimeImmutable::createFromFormat('!Y-m-d', $value, $timezone);
        if (false === $date || $date->format('Y-m-d') !== $value) {
            throw new BadRequestHttpException('Dates must be valid calendar dates in YYYY-MM-DD format.');
        }

        return $date;
    }

    /**
     * Returns the audit entry id passed in the query string, or null when it is absent.
     */
    private function parseRevisionId(Request $request, string $name): ?int
    {
        $value = $request->query->getString($name);
        if ('' === $value) {
            return null;
        }

        if (1 !== preg_match('/^[1-9]\d{0,17}$/D', $value)) {
            throw new BadRequestHttpException(\sprintf('The "%s" revision must be a positive integer.', $name));
        }

        return (int) $value;
    }

    /**
     * Query on the revisions of a single object, ordered by audit entry id.
     */
    private function createRevisionQuery(string $entity, string $id, string $direction = 'ASC'): Query
    {
        return $this->reader->createQuery($entity, ['object_id' => $id, 'page_size' => null])
            ->resetOrderBy()
            ->addOrderBy(Query::ID, $direction)
        ;
    }

    /**
     * Sorts the audited models; ties on action count or latest activity are broken by name (A-Z).
     *
     * @template T of array{count: int, latest: ?Entry}
     *
     * @param array<array-key, T> $audited audit summaries indexed by model FQCN
     *
     * @return array<array-key, T>
     */
    private function sortAudited(array $audited, EntitySort $sort): array
    {
        uksort($audited, static function (int|string $a, int|string $b) use ($audited, $sort): int {
            $byName = strcasecmp(class_basename((string) $a), class_basename((string) $b)) ?: strcmp((string) $a, (string) $b);

            return match ($sort) {
                EntitySort::NameAsc => $byName,
                EntitySort::NameDesc => -$byName,
                EntitySort::CountAsc => ($audited[$a]['count'] <=> $audited[$b]['count']) ?: $byName,
                EntitySort::CountDesc => ($audited[$b]['count'] <=> $audited[$a]['count']) ?: $byName,
                EntitySort::ActivityAsc => (($audited[$a]['latest']?->createdAt?->getTimestamp() ?? 0) <=> ($audited[$b]['latest']?->createdAt?->getTimestamp() ?? 0)) ?: $byName,
                EntitySort::ActivityDesc => (($audited[$b]['latest']?->createdAt?->getTimestamp() ?? 0) <=> ($audited[$a]['latest']?->createdAt?->getTimestamp() ?? 0)) ?: $byName,
            };
        });

        return $audited;
    }

    /**
     * Filter options (distinct types, users and changed fields) of the stream of a model, for schema v2 tables (blame
     * column) and legacy ones (blame_user column).
     *
     * @return array{types: list<string>, users: list<array{id: string, name: string}>, hasAnonymous: bool, fields: list<string>}
     */
    private function getFilterOptions(string $entity): array
    {
        $connection = $this->connection($entity);
        $auditTable = $this->reader->getEntityAuditTableName($entity);
        $columns = $connection->getSchemaBuilder()->getColumnListing($auditTable);

        // the changed field filter needs JSON search and the schema v2 structure (schema_version column)
        $fields = \in_array('schema_version', $columns, true) && JsonPlatformHelper::isJsonSearchSupported($connection) ? $this->getAuditedFields($entity) : [];

        if (null !== $this->configuration()->getReadScope()) {
            return $this->getScopedFilterOptions($entity) + ['fields' => $fields];
        }

        /** @var list<string> $types */
        $types = array_values(array_filter($connection->table($auditTable)->distinct()->orderBy('type')->pluck('type')->all(), \is_string(...)));

        $users = [];
        if (\in_array('blame', $columns, true)) {
            // the username is in the blame JSON, which no index covers: only the latest row of each user is read, its
            // id found through the blame_id index (a user is listed once, under their latest username)
            $latest = $connection->table($auditTable)->selectRaw('MAX(id) AS id')->whereNotNull('blame_id')->groupBy('blame_id');
            $rows = $connection->table($auditTable, 'a')->joinSub($latest, 'latest', 'a.id', '=', 'latest.id')->get(['a.blame_id', 'a.blame'])->all();
            foreach ($rows as $row) {
                $row = (array) $row;
                $blame = \is_string($row['blame'] ?? null) ? json_decode($row['blame'], true) : null;
                $users[] = $this->filterUser($row['blame_id'] ?? null, \is_array($blame) ? ($blame['username'] ?? null) : null);
            }

            usort($users, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);
        } elseif (\in_array('blame_user', $columns, true)) {
            $rows = $connection->table($auditTable)->distinct()->whereNotNull('blame_id')->orderBy('blame_id')->get(['blame_id', 'blame_user'])->all();
            foreach ($rows as $row) {
                $row = (array) $row;
                $users[] = $this->filterUser($row['blame_id'] ?? null, $row['blame_user'] ?? null);
            }
        }

        return [
            'types' => $types,
            'users' => $users,
            'hasAnonymous' => $connection->table($auditTable)->whereNull('blame_id')->exists(),
            'fields' => $fields,
        ];
    }

    /**
     * Types and users of the stream of a model under a read scope: the scope only applies to the queries of the
     * reader, so they are read from its entries (the most recent ObjectHistory::MAX_AUTHOR_ENTRIES), never from the
     * whole audit table, which holds the entries of the other readers (tenants…) too.
     *
     * @return array{types: list<string>, users: list<array{id: string, name: string}>, hasAnonymous: bool}
     */
    private function getScopedFilterOptions(string $entity): array
    {
        $types = [];
        $users = [];
        $anonymous = false;
        $read = 0;
        foreach ($this->reader->createQuery($entity, ['page_size' => null])->iterate() as $row) {
            if (++$read > ObjectHistory::MAX_AUTHOR_ENTRIES) {
                break;
            }

            if (\is_string($row['type'] ?? null)) {
                $types[$row['type']] = $row['type'];
            }

            $userId = $row['blame_id'] ?? null;
            if (!\is_scalar($userId) || '' === (string) $userId) {
                $anonymous = true;

                continue;
            }

            // the rows come newest first: a user is listed under their latest username (blame JSON, or the
            // blame_user column of a legacy table)
            if (!isset($users[(string) $userId])) {
                $blame = \is_string($row['blame'] ?? null) ? json_decode($row['blame'], true) : null;
                $users[(string) $userId] = $this->filterUser($userId, \is_array($blame) ? ($blame['username'] ?? null) : ($row['blame_user'] ?? null));
            }
        }

        sort($types);
        $users = array_values($users);
        usort($users, static fn (array $a, array $b): int => [mb_strtolower($a['name']), $a['id']] <=> [mb_strtolower($b['name']), $b['id']]);

        return ['types' => $types, 'users' => $users, 'hasAnonymous' => $anonymous];
    }

    /**
     * Tells whether the viewer has pages for a model: audited, with an audit table (skip_disabled_entities leaves a
     * disabled model without one).
     */
    private function isBrowsable(string $entity): bool
    {
        return $this->reader->getProvider()->isAuditable($entity) && $this->reader->getProvider()->hasAuditTable($entity);
    }

    /**
     * @return array{id: string, name: string}
     */
    private function filterUser(mixed $blameId, mixed $username): array
    {
        $id = \is_scalar($blameId) ? (string) $blameId : '';

        return ['id' => $id, 'name' => \is_string($username) && '' !== $username ? $username : $id];
    }

    /**
     * The attributes of a model that may appear in its audit entries, read from the columns of its table rather than
     * from the audit table: the audited columns when the model lists them, minus the ignored columns and the
     * incrementing key.
     *
     * @return list<string>
     */
    private function getAuditedFields(string $entity): array
    {
        if (!is_a($entity, Model::class, true) || !new \ReflectionClass($entity)->isInstantiable()) {
            return [];
        }

        $configuration = $this->configuration();
        $options = $configuration->getEntities()[$entity] ?? [];
        $ignored = [...$configuration->getIgnoredColumns(), ...array_filter(\is_array($options['ignored_columns'] ?? null) ? $options['ignored_columns'] : [], \is_string(...))];
        $audited = \is_array($options['audited_columns'] ?? null) ? array_filter($options['audited_columns'], \is_string(...)) : [];

        $model = new $entity();
        $columns = $model->getConnection()->getSchemaBuilder()->getColumnListing($model->getTable());
        $fields = array_values(array_diff(
            [] === $audited ? $columns : array_intersect($columns, $audited),
            $ignored,
            $model->getIncrementing() ? [$model->getKeyName()] : [],
        ));
        sort($fields);

        return $fields;
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function render(string $view, array $parameters): Response
    {
        return new Response($this->views->make($view, $parameters)->render());
    }
}
