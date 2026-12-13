<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Http\Controllers;

use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Tool\AuditTools;
use DH\AuditorLaravel\Http\Middleware\AuthorizeViewer;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use Psr\Log\LoggerInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * The read-only MCP server of the audit log over Streamable HTTP, without session: each request is served on its own,
 * as the McpController of auditor-bundle.
 *
 * The client is authenticated by the "mcp.http.guard" guard (a token guard, such as Sanctum's), here rather than by an
 * "auth" middleware, so that a client without credentials always gets the 401 and the WWW-Authenticate header MCP
 * clients look for (the "auth" middleware answers without it, or redirects to a login page). A user who does not pass
 * the "required_ability" Gate ability gets a 403, without WWW-Authenticate (the "viewAudit" ability of the viewer when
 * the option is null and the application defines it, as the bundle's endpoint usually sits under the firewall of the
 * viewer). Otherwise the server reads as that user: the guard becomes the default one, which the role checker and the read scope read.
 * The "auditor.mcp" route answers 404 while auditor is disabled (EnsureAuditorIsEnabled).
 */
final readonly class McpController
{
    public function __construct(
        private AuditTools $tools,
        private AuthFactory $auth,
        private Gate $gate,
        private ?string $guard,
        private ?string $requiredAbility,
        private ?LoggerInterface $logger = null,
    ) {}

    public function __invoke(Request $request): Response
    {
        $user = $this->auth->guard($this->guard)->user();
        if (null !== $user && null !== $this->guard) {
            $this->auth->shouldUse($this->guard);
        }

        $ability = $this->requiredAbility ?? ($this->gate->has(AuthorizeViewer::ABILITY) ? AuthorizeViewer::ABILITY : null);
        if (null === $user) {
            return new JsonResponse(
                ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32_001, 'message' => 'Authentication required.']],
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer'],
            );
        }

        // authenticated, but not allowed: other credentials of the same user would not help
        if (null !== $ability && !$this->gate->forUser($user)->allows($ability)) {
            return new JsonResponse(
                ['jsonrpc' => '2.0', 'id' => null, 'error' => ['code' => -32_001, 'message' => 'Access denied.']],
                Response::HTTP_FORBIDDEN,
            );
        }

        $factory = new Psr17Factory();
        $psrRequest = new PsrHttpFactory($factory, $factory, $factory, $factory)->createRequest($request);

        $builder = AuditorMcpServer::builder($this->tools);
        if ($this->logger instanceof LoggerInterface) {
            $builder->setLogger($this->logger);
        }

        // host and origin checks belong to the application (TrustHosts) and its middleware
        $response = $builder->build()->run(new StreamableHttpTransport($psrRequest, $factory, $factory, $this->logger, []));

        return new HttpFoundationFactory()->createResponse($response);
    }
}
