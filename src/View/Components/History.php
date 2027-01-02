<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\View\Components;

use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\History\HistoryGrouper;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\RootQuery;
use DH\AuditorLaravel\History\HistoryElementInterface;
use DH\AuditorLaravel\History\Phrase;
use DH\AuditorLaravel\Viewer\AuditViewerUrlGenerator;
use DH\AuditorLaravel\Viewer\HistoryRows;
use Illuminate\Container\Container;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\View\Component;

/**
 * <x-auditor::history :model="$post" :with="$post->comments" />: the history of an audited model (and of the models
 * attached to it) in a page of the application, its own elements mixed in by sort key, as the <twig:DhAuditor:History>
 * component of auditor-bundle.
 *
 * One page of actions at a time: the "older" link reloads the current page (in a Livewire component, the page that holds
 * it) with the cursor of the next actions in the query string (the "cursor-parameter" attribute, "auditor_after" by
 * default). An element of the application lands on the page whose actions surround it, so that it is shown once whatever
 * the page it is read from.
 */
final class History extends Component
{
    /**
     * Position of the most recent entry of the page (null while the history is empty, or before rendering): on the
     * first page, read the entries recorded since with RootQuery::fetch(since: firstCursor).
     */
    public ?string $firstCursor = null;

    /**
     * @param Model               $model           the audited model
     * @param iterable<mixed>     $with            elements of the application to mix with the actions (HistoryElementInterface)
     * @param null|HistoryGrouper $grouper         grouping of the entries into actions (one per transaction by default)
     * @param null|int            $limit           actions per page (the page size of the viewer by default); with a grouper that has a key of its own, entries per page, more when needed to keep the last action whole
     * @param bool                $attached        whether the actions on the models attached to the subject are included
     * @param bool|string         $details         technical details of the actions: false, true ("true", "1", "false" and "0" too), or the Gate ability that sees them
     * @param null|string         $after           cursor of the page to read (read from the query string by default); unlike the one of the query string, an invalid cursor given here is an error
     * @param string              $cursorParameter query string parameter of the cursor
     * @param null|string         $elementView     view that renders one element of the application, given as $element (by default: its HTML when it is Htmlable, its text otherwise)
     */
    public function __construct(
        public Model $model,
        public iterable $with = [],
        public ?HistoryGrouper $grouper = null,
        public ?int $limit = null,
        public bool $attached = true,
        public bool|string $details = false,
        public ?string $after = null,
        public string $cursorParameter = 'auditor_after',
        public ?string $elementView = null,
    ) {}

    public function render(): View
    {
        $container = Container::getInstance();
        $reader = $container->make(Reader::class);
        \assert($reader instanceof Reader);

        $elements = [];
        foreach ($this->with as $element) {
            if (!$element instanceof HistoryElementInterface) {
                throw new \InvalidArgumentException(\sprintf('The elements of the <x-auditor::history> component implement %s, %s given.', HistoryElementInterface::class, get_debug_type($element)));
            }

            $elements[] = $element;
        }

        usort($elements, static fn (HistoryElementInterface $a, HistoryElementInterface $b): int => $b->getSortKey() <=> $a->getSortKey());

        $request = $container->make('request');
        \assert($request instanceof Request);
        $after = $this->after ?? $this->cursorOf($request);

        [$query, $root] = $this->query($reader);

        /** @var list<array{row: null|array{item: HistoryItem, phrase: Phrase, context: ?Phrase}, element: ?HistoryElementInterface}> $rows */
        $rows = [];
        $olderUrl = null;
        if (!$query instanceof RootQuery) {
            // no history to read: the elements alone
            $rows = \array_map(static fn (HistoryElementInterface $element): array => ['row' => null, 'element' => $element], $elements);
        } else {
            $configuration = $reader->getProvider()->getConfiguration();
            \assert($configuration instanceof Configuration);
            $limit = $this->limit ?? $configuration->getViewerPageSize();
            // an invalid "after" attribute, or a page size below 1, is an error of the application and is thrown. One
            // action per transaction: a page of $limit transactions; a key of its own may group several, read by entries
            $page = ($this->grouper?->groupsByTransaction() ?? true)
                ? $query->fetchTransactions($limit, $after)
                : $query->fetch($limit, $after, groupKey: $this->grouper);

            $this->firstCursor = $page->firstCursor;

            // the elements of this page: newer than the first entry of the next page, and no newer than the first
            // entry of this one unless it is the first page
            $upper = null === $after || $page->isEmpty() ? null : $page->entries[0]->getSortKey();
            $lower = null;
            if ($page->hasMore) {
                $next = $query->fetch(1, $page->lastCursor, groupKey: false);
                $lower = $next->isEmpty() ? null : $next->entries[0]->getSortKey();
            }

            if (null !== $after && $page->isEmpty()) {
                // past the end of the history (its last entries pruned since the link was made): the elements were
                // shown on the previous pages
                $elements = [];
            }

            $elements = array_values(array_filter($elements, static fn (HistoryElementInterface $element): bool => (null === $upper || $element->getSortKey() <= $upper) && (null === $lower || $element->getSortKey() > $lower)));

            $historyRows = $container->make(HistoryRows::class);
            \assert($historyRows instanceof HistoryRows);
            foreach ($historyRows->build($page->group($this->grouper), [$query->getRootClass(), $query->getRootId()]) as $row) {
                $key = $row['item']->entries[0]->getSortKey();
                while ([] !== $elements && $elements[0]->getSortKey() > $key) {
                    $rows[] = ['row' => null, 'element' => array_shift($elements)];
                }

                $rows[] = ['row' => $row, 'element' => null];
            }

            foreach ($elements as $element) {
                $rows[] = ['row' => null, 'element' => $element];
            }

            if ($page->hasMore && null !== $page->lastCursor) {
                $olderUrl = $this->olderUrl($request, $page->lastCursor);
            }
        }

        $urlGenerator = $container->make(AuditViewerUrlGenerator::class);
        \assert($urlGenerator instanceof AuditViewerUrlGenerator);

        /** @var View */
        return view('auditor::components.history', [
            'rows' => $rows,
            'root' => $root,
            'olderUrl' => $olderUrl,
            'viewerUrl' => null === $root ? null : $urlGenerator->generateEntityUrl($this->model),
            'showDetails' => $this->showDetails($container),
        ]);
    }

    /**
     * The history of the model and the model as the links of the viewer name it ("FQCN:id"), or nulls when it has no
     * history the reader may see.
     *
     * @return array{?RootQuery, ?string}
     */
    private function query(Reader $reader): array
    {
        $class = $this->model::class;
        $provider = $reader->getProvider();
        if (!$provider->hasAuditTable($class)) {
            return [null, null];
        }

        $id = $this->model->getKey();
        if ($id instanceof \Stringable) {
            $id = (string) $id;
        }

        // a model that is not saved yet, or a key that cannot be turned into a string
        if (!\is_int($id) && (!\is_string($id) || '' === $id)) {
            return [null, null];
        }

        try {
            $query = $reader->createRootQuery($class, $id, $this->attached ? [] : ['include' => [$class]]);
        } catch (AccessDeniedException) {
            return [null, null];
        }

        return [$query, $class.':'.$id];
    }

    /**
     * The current page with the cursor $cursor in its query string. When Livewire renders its components again, the
     * request is its endpoint, not the page of the reader: the URL is then relative to that page ("?…"), the other
     * parameters read from the Referer.
     */
    private function olderUrl(Request $request, string $cursor): string
    {
        $url = $request->getBaseUrl().$request->getPathInfo();
        $parameters = $request->query->all();
        if ($request->hasHeader('X-Livewire')) {
            $url = '';
            parse_str((string) parse_url((string) $request->headers->get('Referer'), PHP_URL_QUERY), $parameters);
        }

        $parameters[$this->cursorParameter] = $cursor;

        return $url.'?'.http_build_query($parameters);
    }

    /**
     * Cursor of the query string, when it holds one: a cursor edited by hand (or "?auditor_after[]=") shows the first
     * page.
     */
    private function cursorOf(Request $request): ?string
    {
        $cursor = $request->query->all()[$this->cursorParameter] ?? null;

        return \is_string($cursor) && RootQuery::isCursor($cursor) ? $cursor : null;
    }

    private function showDetails(Container $container): bool
    {
        if (\is_bool($this->details)) {
            return $this->details;
        }

        // details="true" (without the colon of a PHP expression) is the string "true", not an ability
        if (\in_array($this->details, ['true', '1', 'false', '0'], true)) {
            return \in_array($this->details, ['true', '1'], true);
        }

        $gate = $container->make(Gate::class);
        \assert($gate instanceof Gate);

        return $gate->allows($this->details);
    }
}
