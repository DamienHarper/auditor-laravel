<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Logging;

use Illuminate\Container\Container;
use Psr\Log\AbstractLogger;

/**
 * Writes to a channel of config/logging.php, found when a message is logged: the provider keeps its logger for the life
 * of the process, while each request of Octane has its own container.
 *
 * The placeholders of the message are replaced here: a channel only does it with "replace_placeholders".
 *
 * @internal
 */
final class ChannelLogger extends AbstractLogger
{
    /**
     * @param null|string $channel null for the default channel
     */
    public function __construct(private readonly ?string $channel = null) {}

    /**
     * @param mixed        $level
     * @param array<mixed> $context
     */
    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $replacements = [];
        foreach ($context as $key => $value) {
            if (\is_scalar($value)) {
                $replacements['{'.$key.'}'] = (string) $value;
            }
        }

        \assert(\is_string($level));
        Container::getInstance()->make('log')->channel($this->channel)->log($level, strtr((string) $message, $replacements), $context);
    }
}
