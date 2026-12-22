<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Viewer;

use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\AuditorLaravel\Helper\UrlHelper;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Database\Eloquent\Model;

/**
 * Generates links to the audit viewer, so that an application does not depend on the route names
 * and parameters of the viewer, nor on the way a model class is encoded in its URLs.
 *
 * The URLs are relative unless $absolute is true or the viewer is on a domain of its own (viewer.domain).
 *
 * Every method returns null when the viewer cannot show the page: viewer disabled (its routes are
 * not registered), auditor disabled, or model class not audited. Access rights are not checked:
 * use isViewable() of the viewer helpers to hide a link from users who cannot open it.
 */
final readonly class AuditViewerUrlGenerator
{
    public const string ENTITY_STREAM_ROUTE = 'auditor.entity';

    public const string TRANSACTION_STREAM_ROUTE = 'auditor.transaction';

    public const string USER_STREAM_ROUTE = 'auditor.user';

    public function __construct(
        private EloquentProvider $provider,
        private UrlGenerator $urlGenerator,
        private bool $viewerEnabled,
        private bool $hasDomain = false,
    ) {}

    /**
     * Returns the URL of the audit stream of a model.
     *
     * - a model: the history of that object (null while it has no key yet);
     * - a class name: the stream of the whole class, or of one object when $id is given.
     *
     * The filters are added to the query string. The stream of a class takes type, user, field, date_from, date_to and
     * page; the history of an object takes what, who, field, origin, when (7, 30 or 90 days) and attached, and gets the
     * type and user filters as what and who.
     *
     * @param class-string|Model                                    $entity
     * @param array<string, null|bool|float|int|string|\Stringable> $filters viewer filters added to the query string
     */
    public function generateEntityUrl(Model|string $entity, int|string|\Stringable|null $id = null, array $filters = [], bool $absolute = false): ?string
    {
        $class = \is_string($entity) ? mb_ltrim($entity, '\\') : $entity::class;
        if (!$this->isViewerAvailable() || !$this->provider->isAuditable($class)) {
            return null;
        }

        if ($entity instanceof Model) {
            $id ??= $this->getObjectId($entity);
            if (null === $id) {
                return null;
            }
        }

        $parameters = array_filter($filters, static fn (mixed $value): bool => null !== $value && '' !== $value);
        if (null !== $id && '' !== (string) $id) {
            // the history of an object names these filters "what" and "who"
            foreach (['type' => 'what', 'user' => 'who'] as $streamName => $historyName) {
                if (isset($parameters[$streamName])) {
                    $parameters[$historyName] ??= $parameters[$streamName];
                    unset($parameters[$streamName]);
                }
            }
        }

        $parameters['entity'] = UrlHelper::namespaceToParam($class);
        if (null !== $id && '' !== (string) $id) {
            $parameters['id'] = (string) $id;
        }

        return $this->url(self::ENTITY_STREAM_ROUTE, $parameters, $absolute);
    }

    /**
     * Returns the URL of the page grouping every change made in one database transaction
     * ($entry->transactionId), optionally opened from the history of an object ("FQCN:id"), which offers the previous and
     * next actions of that history. Null for an entry without transaction id.
     */
    public function generateTransactionUrl(?string $transactionId, bool $absolute = false, ?string $root = null): ?string
    {
        if (null === $transactionId || '' === $transactionId || !$this->isViewerAvailable()) {
            return null;
        }

        return $this->url(self::TRANSACTION_STREAM_ROUTE, ['hash' => $transactionId] + (null === $root || '' === $root ? [] : ['root' => $root]), $absolute);
    }

    /**
     * Returns the URL of the activity timeline of one user ($entry->userId, the recorded blame_id). Null for an
     * anonymous entry.
     */
    public function generateUserUrl(int|string|null $userId, bool $absolute = false): ?string
    {
        if ('' === (string) $userId || !$this->isViewerAvailable()) {
            return null;
        }

        return $this->url(self::USER_STREAM_ROUTE, ['id' => (string) $userId], $absolute);
    }

    /**
     * @param array<string, mixed> $parameters
     */
    private function url(string $route, array $parameters, bool $absolute): string
    {
        // a viewer on a domain of its own (viewer.domain) is linked from the pages of the others
        return $this->urlGenerator->route($route, $parameters, $absolute || $this->hasDomain);
    }

    private function isViewerAvailable(): bool
    {
        return $this->viewerEnabled && $this->provider->getAuditor()->getConfiguration()->enabled;
    }

    private function getObjectId(Model $model): ?string
    {
        $id = $model->getKey();
        if ($id instanceof \Stringable) {
            $id = (string) $id;
        }

        return null === $id || '' === $id || !\is_scalar($id) ? null : (string) $id;
    }
}
