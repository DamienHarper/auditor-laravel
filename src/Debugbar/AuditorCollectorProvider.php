<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Debugbar;

use DH\Auditor\Event\LifecycleEvent;
use DH\Auditor\Provider\Eloquent\Auditing\DirectQuery\DirectQueryEvent;
use DH\AuditorLaravel\Tests\Debugbar\AuditorCollectorTest;
use Fruitcake\LaravelDebugbar\LaravelDebugbar;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Events\TransactionCommitted;
use Illuminate\Database\Events\TransactionRolledBack;

/**
 * Adds the "auditor" tab to Laravel Debugbar, which calls it when it boots: never when it is disabled.
 *
 * @internal
 *
 * @see AuditorCollectorTest
 */
final readonly class AuditorCollectorProvider
{
    public function __construct(private LaravelDebugbar $debugbar) {}

    public function __invoke(Dispatcher $events): void
    {
        if (!$this->debugbar->shouldCollect(AuditorCollector::NAME)) {
            return;
        }

        $recorder = new WriteRecorder();
        $this->debugbar->addCollector(new AuditorCollector($recorder));

        $events->listen(QueryExecuted::class, $recorder->onQuery(...));
        $events->listen(TransactionCommitted::class, $recorder->onCommit(...));
        $events->listen(TransactionRolledBack::class, $recorder->onRollBack(...));
        $events->listen(LifecycleEvent::class, $recorder->onEntry(...));
        $events->listen(DirectQueryEvent::class, $recorder->onDirectQuery(...));
    }
}
