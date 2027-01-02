<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Viewer;

use DH\Auditor\History\HistoryItem;
use DH\Auditor\Integrity\Checkpoint;
use DH\Auditor\Integrity\CheckpointKind;
use DH\Auditor\Integrity\IntegrityStatus;
use DH\Auditor\Integrity\SignatureStatus;
use DH\Auditor\Integrity\VerificationRecord;
use DH\Auditor\Model\Entry;
use DH\Auditor\Provider\Eloquent\Configuration;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Reader\Reader;
use DH\AuditorLaravel\Viewer\IntegrityStatuses;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class IntegrityStatusesTest extends TestCase
{
    private const string POST = 'App\Models\Post';

    private const string COMMENT = 'App\Models\Comment';

    public function testOffReadsNothing(): void
    {
        $statuses = $this->statuses(enabled: false);

        $this->assertSame([], $statuses->all());
        $this->assertNull($statuses->of(self::POST));
    }

    public function testModelsSharingATableAreGroupedUnderIt(): void
    {
        $post = $this->integrityStatus(self::POST, 'posts_audit');
        $comment = $this->integrityStatus(self::COMMENT, 'comments_audit');
        $shared = $this->integrityStatus('App\Models\SharedComment', 'comments_audit');

        $tables = $this->statuses()->byTable([self::POST => $post, self::COMMENT => $comment, 'App\Models\SharedComment' => $shared]);

        $this->assertSame(['comments_audit', 'posts_audit'], array_keys($tables));
        $this->assertSame($comment, $tables['comments_audit']['status']);
        $this->assertSame([self::COMMENT, 'App\Models\SharedComment'], $tables['comments_audit']['entities']);
        $this->assertSame([self::POST], $tables['posts_audit']['entities']);
        $this->assertFalse($tables['posts_audit']['late']);
    }

    public function testAVerificationIsLateAfterTwoMissedRuns(): void
    {
        // every day at 3:00, verified on January 1st at 3:00: the runs of the 2nd and 3rd are missed once the one of the 4th
        // starts (the run in progress may still record)
        $statuses = $this->statuses(schedule: '0 3 * * *', timezone: 'UTC');
        $status = $this->integrityStatus(self::POST, 'posts_audit', $this->record('2026-01-01 03:00:00'));

        $this->assertFalse($statuses->isLate($status, new \DateTimeImmutable('2026-01-04 02:59:59', new \DateTimeZone('UTC'))));
        $this->assertFalse($statuses->isLate($status, new \DateTimeImmutable('2026-01-04 03:00:00', new \DateTimeZone('UTC'))));
        $this->assertTrue($statuses->isLate($status, new \DateTimeImmutable('2026-01-04 03:00:01', new \DateTimeZone('UTC'))));
    }

    public function testTheLatestRunTellsWhetherTheVerificationIsLate(): void
    {
        // a failure of January 1st, which the verifications from the last seal recorded every day since do not clear
        $failed = new VerificationRecord('posts_audit', new \DateTimeImmutable('2026-01-01 03:00:00', new \DateTimeZone('UTC')), false, 1, 10, 10, str_repeat('0', 64), ['modified_entry' => 1]);
        $status = new IntegrityStatus(self::POST, 'posts_audit', $failed, SignatureStatus::Unsigned, lastRunAt: new \DateTimeImmutable('2026-01-09 03:00:00', new \DateTimeZone('UTC')));

        $this->assertFalse($this->statuses(schedule: '0 3 * * *', timezone: 'UTC')->isLate($status, new \DateTimeImmutable('2026-01-10 04:00:00', new \DateTimeZone('UTC'))));
    }

    public function testTheScheduleIsReadInItsTimezone(): void
    {
        // 3:00 in Paris is 2:00 UTC in winter
        $statuses = $this->statuses(schedule: '0 3 * * *', timezone: 'Europe/Paris');
        $status = $this->integrityStatus(self::POST, 'posts_audit', $this->record('2026-01-01 02:00:00'));

        $this->assertFalse($statuses->isLate($status, new \DateTimeImmutable('2026-01-04 02:00:00', new \DateTimeZone('UTC'))));
        $this->assertTrue($statuses->isLate($status, new \DateTimeImmutable('2026-01-04 02:00:01', new \DateTimeZone('UTC'))));
    }

    public function testNeverLateWithoutScheduleNorVerification(): void
    {
        $late = new \DateTimeImmutable('2030-01-01');

        $this->assertFalse($this->statuses()->isLate($this->integrityStatus(self::POST, 'posts_audit', $this->record('2026-01-01 03:00:00')), $late));
        $this->assertFalse($this->statuses(schedule: '0 3 * * *')->isLate($this->integrityStatus(self::POST, 'posts_audit'), $late));
        $this->assertFalse($this->statuses(schedule: 'not a cron')->isLate($this->integrityStatus(self::POST, 'posts_audit', $this->record('2026-01-01 03:00:00')), $late));
    }

    public function testAnActionIsSealedWhenTheLastSealCoversEachOfItsEntries(): void
    {
        $postSeal = $this->seal('posts_audit', 10, '2026-01-02 00:00:00');
        $commentSeal = $this->seal('comments_audit', 5, '2026-01-03 00:00:00');
        $all = [
            self::POST => $this->integrityStatus(self::POST, 'posts_audit', $this->record('2026-01-02 00:00:00', 1), $postSeal),
            self::COMMENT => $this->integrityStatus(self::COMMENT, 'comments_audit', $this->record('2026-01-03 00:00:00', 2, 'comments_audit'), $commentSeal),
        ];
        $statuses = $this->statuses();

        // the oldest seal of the tables of the action, which covers every change of it
        $this->assertSame($postSeal->createdAt, $statuses->sealedAt($this->item([self::POST, 10], [self::COMMENT, 5]), $all));
        $this->assertSame($postSeal->createdAt, $statuses->sealedAt($this->item([self::POST, 1]), $all));
        // written since the seal, or before the verified part of the chain
        $this->assertNull($statuses->sealedAt($this->item([self::POST, 10], [self::COMMENT, 6]), $all));
        $this->assertNull($statuses->sealedAt($this->item([self::COMMENT, 1]), $all));
        // no chained entry
        $this->assertNull($statuses->sealedAt($this->item([self::POST, 10], [self::COMMENT, 5], ['App\Models\Tag', 99]), $all), 'an entry not chained, which can be changed unseen');
        $this->assertNull($statuses->sealedAt($this->item(['App\Models\Tag', 1]), $all));
    }

    public function testAnUntrustedRecordSealsNothing(): void
    {
        $all = [self::POST => $this->integrityStatus(self::POST, 'posts_audit', $this->record('2026-01-02 00:00:00', 1), $this->seal('posts_audit', 10, '2026-01-02 00:00:00'), SignatureStatus::Invalid)];

        $this->assertNull($this->statuses()->sealedAt($this->item([self::POST, 5]), $all));
    }

    public function testTheStatusesOfTheModelsOfAPageAreReadWithTheKnownOnesKept(): void
    {
        $known = [self::POST => $this->integrityStatus(self::POST, 'posts_audit')];

        // the other model is not audited by this reader: no status
        $this->assertSame($known, $this->statuses()->ofItems([$this->item([self::POST, 1], [self::COMMENT, 2])], $known));
        $this->assertSame([], $this->statuses(enabled: false)->ofItems([$this->item([self::POST, 1])]));
        $this->assertSame([], $this->statuses()->ofItems([$this->item([self::POST, 1])], [self::POST => null]), 'known without status');
    }

    private function statuses(bool $enabled = true, ?string $schedule = null, ?string $timezone = null): IntegrityStatuses
    {
        return new IntegrityStatuses(new Reader(new EloquentProvider(new Configuration([]))), $enabled, $schedule, $timezone);
    }

    private function integrityStatus(string $entity, string $table, ?VerificationRecord $record = null, ?Checkpoint $seal = null, SignatureStatus $signature = SignatureStatus::Unsigned): IntegrityStatus
    {
        return new IntegrityStatus($entity, $table, $record, $signature, $seal);
    }

    private function record(string $verifiedAt, ?int $firstEntryId = null, string $table = 'posts_audit'): VerificationRecord
    {
        return new VerificationRecord($table, new \DateTimeImmutable($verifiedAt, new \DateTimeZone('UTC')), true, 0, 10, 10, str_repeat('0', 64), firstEntryId: $firstEntryId);
    }

    private function seal(string $table, int $entryId, string $createdAt): Checkpoint
    {
        return new Checkpoint($table, CheckpointKind::Seal, $entryId, str_repeat('a', 64), null, new \DateTimeImmutable($createdAt, new \DateTimeZone('UTC')));
    }

    /**
     * @param array{0: string, 1: int} ...$entries model and id of each entry
     */
    private function item(array ...$entries): HistoryItem
    {
        return new HistoryItem('t', \array_map(static fn (array $entry): Entry => Entry::fromArray(['id' => $entry[1], 'entity' => $entry[0], 'type' => 'update', 'object_id' => '1', 'diffs' => '{}', 'created_at' => new \DateTimeImmutable('2026-01-01')]), $entries));
    }
}
