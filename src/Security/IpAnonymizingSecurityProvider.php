<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Security;

use DH\Auditor\Security\SecurityProviderInterface;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Wraps the configured security provider (built-in or custom) and anonymizes the client IP it returns
 * (anonymize_ip option) through IpUtils::anonymize(), as auditor-bundle does: the last byte of an IPv4, the last 8 bytes
 * of an IPv6. A client address that is not an IP (e.g. "unix:" behind a socket) is kept as it is.
 */
final readonly class IpAnonymizingSecurityProvider implements SecurityProviderInterface
{
    private \Closure $securityProvider;

    public function __construct(callable $securityProvider)
    {
        $this->securityProvider = $securityProvider(...);
    }

    public function __invoke(): array
    {
        $security = ($this->securityProvider)();

        if (!\is_array($security)) {
            throw new \UnexpectedValueException(\sprintf('The security provider must return an array [client IP, guard name], %s returned.', get_debug_type($security)));
        }

        $clientIp = filter_var($security[0] ?? null, FILTER_VALIDATE_IP);
        if (false !== $clientIp) {
            $security[0] = IpUtils::anonymize($clientIp);
        }

        return $security;
    }
}
