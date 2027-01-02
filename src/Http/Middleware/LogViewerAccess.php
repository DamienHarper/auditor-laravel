<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Http\Middleware;

use DH\Auditor\Auditor;
use DH\Auditor\History\BlameOrigin;
use DH\Auditor\Model\TransactionType;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Export\AuditExporter;
use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\User\UserInterface;
use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Enum\EntitySort;
use DH\AuditorLaravel\Helper\UrlHelper;
use DH\AuditorLaravel\Viewer\HistoryFilters;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Http\Request;
use Illuminate\Log\LogManager;
use Symfony\Component\HttpFoundation\Response;

/**
 * Access log of the viewer and of the export (opt-in, "viewer.access_log"), as in auditor-bundle: one line per request,
 * written once the response is known, so that who read or exported the audit can be told. It is an application log,
 * not an audit of reads: nothing is written to the audit tables.
 *
 * It runs before the other middleware of the viewer: a request refused by them (a guest sent to the login page, the
 * "viewAudit" gate) is logged with its status code, as one refused by the view roles. Nothing is logged while auditor
 * is disabled. The user and the client IP come from the user and security providers of the auditor configuration,
 * like those of the audit entries. Of the parameters, only the names the viewer and the export read are logged, and
 * only the values that belong to a closed set (formats, enumerations, page numbers, audited models): a filter value
 * never reaches the log.
 */
final readonly class LogViewerAccess
{
    /**
     * Value logged in place of the value of a query parameter that does not belong to a closed set.
     */
    public const string HIDDEN_VALUE = '***';

    /**
     * Query parameters read by the viewer and the export: the others are only counted.
     */
    private const array KNOWN_PARAMETERS = [
        'after', 'anonymize', 'attached', 'blame_id', 'conflict', 'date_from', 'date_to', 'day', 'details', 'entity', 'field', 'format', 'from',
        'id', 'on', 'origin', 'page', 'root', 'sort', 'to', 'type', 'user', 'what', 'when', 'who',
    ];

    private const array BOOLEANS = ['0', '1', 'true', 'false'];

    public function __construct(
        private Auditor $auditor,
        private EloquentProvider $provider,
        private LogManager $log,
        private Repository $config,
    ) {}

    /**
     * @param \Closure(Request): Response $next
     */
    public function handle(Request $request, \Closure $next): Response
    {
        // the exceptions of the next middleware and of the controller are rendered by the router: a refused request
        // comes back as a response
        $response = $next($request);

        $configuration = $this->auditor->getConfiguration();
        if (!$configuration->enabled) {
            return $response;
        }

        $route = $request->route();
        [$query, $unknown] = $this->query($request);
        $user = $this->user();

        $this->log->channel(AuditorServiceProvider::viewerOptions($this->config->get('auditor.viewer'))['access_log']['channel'])->info('Audit viewer request: '.($route?->getName() ?? $request->path()), [
            'route' => $route?->getName(),
            'method' => $request->getMethod(),
            'route_params' => $route?->parameters() ?? [],
            'query' => $query,
            'unknown_params' => $unknown,
            'status' => $response->getStatusCode(),
            'user' => $user?->username,
            'impersonator' => $user?->impersonator?->username,
            'ip' => $this->clientIp(),
        ]);

        return $response;
    }

    /**
     * @return array{array<string, string>, int} the logged parameters and the count of the unknown ones
     */
    private function query(Request $request): array
    {
        $query = [];
        $unknown = 0;
        // the form of a revert sends its strategy in the body, with a token and a fingerprint that are not logged
        $body = array_intersect_key($request->request->all(), ['conflict' => true]);
        foreach ([...$request->query->all(), ...$body] as $name => $value) {
            $name = (string) $name;
            if (!\in_array($name, self::KNOWN_PARAMETERS, true)) {
                ++$unknown;

                continue;
            }

            $query[$name] = \is_string($value) && $this->isClosedSetValue($name, $value) ? $value : self::HIDDEN_VALUE;
        }

        return [$query, $unknown];
    }

    private function isClosedSetValue(string $name, string $value): bool
    {
        return match ($name) {
            'anonymize', 'attached' => \in_array($value, self::BOOLEANS, true),
            'conflict' => ConflictStrategy::tryFrom($value) instanceof ConflictStrategy,
            'format' => \in_array($value, AuditExporter::FORMATS, true),
            'type', 'what' => TransactionType::tryFrom($value) instanceof TransactionType,
            'origin' => BlameOrigin::tryFrom($value) instanceof BlameOrigin,
            'when' => \in_array($value, \array_map(\strval(...), HistoryFilters::PERIODS), true),
            'sort' => EntitySort::tryFrom($value) instanceof EntitySort,
            'page' => 1 === preg_match('/^\d{1,9}$/D', $value),
            'entity' => \array_key_exists(UrlHelper::paramToNamespace($value), $this->provider->getConfiguration()->getEntities()),
            default => false,
        };
    }

    private function user(): ?UserInterface
    {
        $userProvider = $this->auditor->getConfiguration()->getUserProvider();
        $user = \is_callable($userProvider) ? $userProvider() : null;

        return $user instanceof UserInterface ? $user : null;
    }

    private function clientIp(): ?string
    {
        $securityProvider = $this->auditor->getConfiguration()->getSecurityProvider();
        if (!\is_callable($securityProvider)) {
            return null;
        }

        $security = $securityProvider();

        return \is_array($security) && \is_string($security[0] ?? null) ? $security[0] : null;
    }
}
