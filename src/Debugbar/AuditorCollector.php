<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Debugbar;

use DebugBar\DataCollector\MessagesCollector;
use DH\AuditorLaravel\Tests\Debugbar\AuditorCollectorTest;

/**
 * The "auditor" tab of Laravel Debugbar: the writes of the request, and why some are not audited.
 *
 * @internal
 *
 * @see AuditorCollectorTest
 */
final class AuditorCollector extends MessagesCollector
{
    public const string NAME = 'auditor';

    public function __construct(private readonly WriteRecorder $recorder)
    {
        parent::__construct(self::NAME);
    }

    #[\Override]
    public function reset(): void
    {
        parent::reset();
        $this->recorder->reset();
    }

    #[\Override]
    public function collect(): array
    {
        $this->clear();
        foreach ($this->recorder->writes() as $write) {
            $this->addWrite($write);
        }

        if (0 < $this->recorder->leftOut()) {
            $this->addMessage(\sprintf('%d more writes are not listed.', $this->recorder->leftOut()));
        }

        return parent::collect();
    }

    #[\Override]
    public function getWidgets(): array
    {
        $widgets = parent::getWidgets();
        $widgets[self::NAME]['icon'] = 'history';

        return $widgets;
    }

    private function addWrite(RecordedWrite $write): void
    {
        $outcome = $write->outcome ?? Outcome::Missing;
        $id = $write->id();
        $message = \sprintf('%s %s%s', $write->type, $write->subject, null === $id ? '' : '#'.$id);
        if (Outcome::Audited === $outcome) {
            $message .= [] === $write->fields ? '' : ': '.implode(', ', $write->fields);
        } else {
            $message .= ' is not audited: '.$write->reason;
        }

        $this->addMessage($message, $outcome->value, array_filter([
            'fields' => Outcome::Audited === $outcome ? null : implode(', ', $write->fields),
            'sql' => $write->sql,
            'from' => null === $write->file ? null : $write->file.':'.$write->line,
        ]));

        if (null !== $write->file) {
            $this->messages[array_key_last($this->messages)]['xdebug_link'] = $this->getXdebugLink($write->file, $write->line);
        }
    }
}
