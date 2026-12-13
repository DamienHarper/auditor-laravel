<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Mcp\AuditorMcpServer;
use DH\Auditor\Mcp\Tool\AuditTools;
use Illuminate\Auth\AuthManager;
use Illuminate\Console\Command;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Contracts\Auth\UserProvider;
use Illuminate\Database\QueryException;
use Mcp\Server\Transport\StdioTransport;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * audit:mcp, the read-only MCP server of the audit log over stdio, for an MCP client that starts it as a process, as
 * the audit:mcp command of auditor-bundle.
 *
 * The server reads as the user given by --user, found by the user provider of the guard (--guard, the default guard by
 * default) and authenticated on that guard, which becomes the default one: the "view" roles of the models (Gate
 * abilities) and the read scope see that user, who is forgotten when the server stops (and the default guard put back).
 * Without --user, only the models without "view" roles can be read.
 *
 * Standard output carries the MCP messages only: messages for humans go to the error output.
 */
final class McpServerCommand extends Command
{
    protected $signature = 'audit:mcp
                            {--u|user= : Id or email of the user the server reads as (found by the user provider of the guard)}
                            {--guard= : Guard of the user (the default guard by default)}';

    protected $description = 'Runs the read-only MCP server of the audit log over stdio';

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command runs a read-only MCP (Model Context Protocol) server of the audit
        log over stdio. Configure your MCP client to start it:

          <info>{"command": "php", "args": ["artisan", "audit:mcp", "--user=support@example.com"]}</info>

        The server reads as the given user: the "view" roles of the audited models and the read scope apply.
        HELP;

    /**
     * @var resource
     */
    private $mcpInput = STDIN;

    /**
     * @var resource
     */
    private $mcpOutput = STDOUT;

    public function __construct(
        private readonly AuditTools $tools,
        private readonly ?LoggerInterface $logger = null,
    ) {
        parent::__construct();
    }

    /**
     * Streams of the MCP messages (standard input and output by default).
     *
     * @param resource $input
     * @param resource $output
     *
     * @internal for the tests
     */
    public function setStreams($input, $output): void
    {
        $this->mcpInput = $input;
        $this->mcpOutput = $output;
    }

    public function handle(AuthManager $auth): int
    {
        $output = $this->output->getOutput();
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;

        $guard = null;
        $defaultGuard = null;
        $identifier = $this->option('user');
        if (\is_string($identifier) && '' !== $identifier) {
            $guardName = $this->option('guard');
            $guardName = \is_string($guardName) && '' !== $guardName ? $guardName : null;

            try {
                $guard = $auth->guard($guardName);
            } catch (\InvalidArgumentException $exception) {
                $errors->writeln(\sprintf('<error>%s</error>', $exception->getMessage()));

                return self::FAILURE;
            }

            $provider = method_exists($guard, 'getProvider') ? $guard->getProvider() : null;
            if (!$provider instanceof UserProvider) {
                $errors->writeln(\sprintf('<error>The guard "%s" has no user provider to find the user of the --user option.</error>', $guardName ?? $auth->getDefaultDriver()));

                return self::FAILURE;
            }

            // an email, or the id of the user (auth identifier); a value the database refuses (a name for an integer
            // key on PostgreSQL) finds no one either
            try {
                $user = str_contains($identifier, '@') ? $provider->retrieveByCredentials(['email' => $identifier]) : $provider->retrieveById($identifier);
            } catch (QueryException) {
                $user = null;
            }

            if (!$user instanceof Authenticatable) {
                $errors->writeln(\sprintf('<error>User "%s" not found.</error>', $identifier));

                return self::FAILURE;
            }

            // the guard of the user becomes the default one: the role checker and the read scope read Auth::user()
            if (null !== $guardName) {
                $defaultGuard = $auth->getDefaultDriver();
                $auth->shouldUse($guardName);
            }

            $guard->setUser($user);
            $errors->writeln(\sprintf('auditor MCP server: reading as "%s".', $identifier), OutputInterface::VERBOSITY_VERBOSE);
        } else {
            $errors->writeln('auditor MCP server: no --user, only the models without "view" roles can be read.', OutputInterface::VERBOSITY_VERBOSE);
        }

        try {
            $builder = AuditorMcpServer::builder($this->tools);
            if ($this->logger instanceof LoggerInterface) {
                $builder->setLogger($this->logger);
            }

            $builder->build()->run(new StdioTransport($this->mcpInput, $this->mcpOutput, $this->logger));
        } finally {
            if ($guard instanceof Guard && method_exists($guard, 'forgetUser')) {
                $guard->forgetUser();
            }

            if (null !== $defaultGuard) {
                $auth->shouldUse($defaultGuard);
            }
        }

        return self::SUCCESS;
    }
}
