<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Viewer;

use Cron\CronExpression;
use DH\Auditor\Exception\AccessDeniedException;
use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\History\ChangeExtractor;
use DH\Auditor\History\HistoryItem;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Tests\Viewer\IntegrityStatusesTest;
use Illuminate\Database\QueryException;

/**
 * Integrity of the chained audit tables for the viewer, as the last recorded verifications left it, as auditor-bundle
 * shows it: nothing is verified when a page loads (four queries per chained table, see IntegrityStatusReaderInterface).
 * Off with "viewer.integrity", and without chained table.
 *
 * @see IntegrityStatusesTest
 */
final readonly class IntegrityStatuses
{
    /**
     * Scheduled runs a verification may miss before it is told late.
     */
    public const int LATE_AFTER_RUNS = 2;

    /**
     * @param ?string $verifySchedule "integrity.verify.schedule"
     * @param ?string $timezone       timezone of the schedule (app.schedule_timezone), the default one when null
     */
    public function __construct(
        private Reader $reader,
        private bool $enabled = true,
        private ?string $verifySchedule = null,
        private ?string $timezone = null,
    ) {}

    /**
     * The statuses of the readable chained models, by model; none when off, or while the verification table does not
     * exist yet (the audit tables of a new version not updated).
     *
     * @return array<string, IntegrityStatus>
     */
    public function all(): array
    {
        if (!$this->enabled) {
            return [];
        }

        try {
            return $this->reader->getIntegrityStatuses();
        } catch (QueryException) {
            return [];
        }
    }

    /**
     * The status of one model, null when it is not chained, not readable, or when off.
     */
    public function of(string $entity): ?IntegrityStatus
    {
        if (!$this->enabled) {
            return null;
        }

        try {
            return $this->reader->getIntegrityStatus($entity);
        } catch (AccessDeniedException|InvalidArgumentException) {
            return null;
        } catch (\Throwable $throwable) {
            // a read that fails (the verification table not created yet) leaves the page without its panel
            if ($throwable instanceof QueryException) {
                return null;
            }

            throw $throwable;
        }
    }

    /**
     * The statuses of the models whose entries $items hold, each read once (see of()), the $known ones kept: only the
     * tables of a page are read, not those of every chained model.
     *
     * @param list<HistoryItem>               $items
     * @param array<string, ?IntegrityStatus> $known    statuses already read, null for a model without one
     * @param bool                            $complete whether $known holds every status there is (all()): none is read
     *
     * @return array<string, IntegrityStatus>
     */
    public function ofItems(array $items, array $known = [], bool $complete = false): array
    {
        if ($complete) {
            return array_filter($known, static fn (?IntegrityStatus $status): bool => $status instanceof IntegrityStatus);
        }

        $read = array_fill_keys(array_keys($known), true);
        $known = array_filter($known, static fn (?IntegrityStatus $status): bool => $status instanceof IntegrityStatus);
        foreach ($items as $item) {
            foreach ($item->entries as $entry) {
                $entity = ChangeExtractor::entityOf($entry);
                if (isset($read[$entity])) {
                    continue;
                }

                $read[$entity] = true;
                $status = $this->of($entity);
                if ($status instanceof IntegrityStatus) {
                    $known[$entity] = $status;
                }
            }
        }

        return $known;
    }

    /**
     * The statuses of $all grouped by audit table (models sharing a table share its status), by table name.
     *
     * @param array<string, IntegrityStatus> $all
     *
     * @return array<string, array{status: IntegrityStatus, entities: list<string>, late: bool}>
     */
    public function byTable(array $all): array
    {
        $tables = [];
        foreach ($all as $entity => $status) {
            $tables[$status->auditTable] ??= ['status' => $status, 'entities' => [], 'late' => $this->isLate($status)];
            $tables[$status->auditTable]['entities'][] = $entity;
        }

        ksort($tables, SORT_STRING);

        return $tables;
    }

    /**
     * Whether LATE_AFTER_RUNS runs of "integrity.verify.schedule" went by since the latest recorded run without
     * recording (the run in progress not counted): the scheduled verification stopped, or fails before recording. Never without that schedule (verifications run from cron
     * cannot be told late), nor for a table never verified (its state says it).
     */
    public function isLate(IntegrityStatus $status, ?\DateTimeImmutable $now = null): bool
    {
        // the latest run: after a failure, the verifications from the last seal recorded since are runs too
        $lastRun = $status->lastRunAt;
        if (null === $this->verifySchedule || !$lastRun instanceof \DateTimeImmutable) {
            return false;
        }

        try {
            $cron = new CronExpression($this->verifySchedule);
            // the schedule runs in its own timezone, as the scheduler of Laravel reads it
            $timezone = new \DateTimeZone($this->timezone ?? date_default_timezone_get());
            $due = $cron->getNextRunDate($lastRun->setTimezone($timezone), self::LATE_AFTER_RUNS);
        } catch (\Throwable) {
            return false;
        }

        return ($now ?? new \DateTimeImmutable()) > \DateTimeImmutable::createFromInterface($due);
    }

    /**
     * When the last seal covering every entry of $item (those the page read) was made: null when one of them is not
     * covered (not chained, written since, or the table not verified yet, see IntegrityStatus::isSealed()), so that the
     * mark never claims a change of the changes shown would break a seal while one of them can be changed unseen.
     *
     * @param array<string, IntegrityStatus> $all
     */
    public function sealedAt(HistoryItem $item, array $all): ?\DateTimeImmutable
    {
        $sealedAt = null;
        foreach ($item->entries as $entry) {
            $status = $all[ChangeExtractor::entityOf($entry)] ?? null;
            if (!$status instanceof IntegrityStatus || null === $entry->id || !$status->isSealed($entry->id) || !$status->lastSeal instanceof Checkpoint) {
                return null;
            }

            // the oldest of the seals involved: the one that covers every change of the action
            $sealedAt = !$sealedAt instanceof \DateTimeImmutable || $status->lastSeal->createdAt < $sealedAt ? $status->lastSeal->createdAt : $sealedAt;
        }

        return $sealedAt;
    }
}
