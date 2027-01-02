<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Console;

use DH\Auditor\Exception\InvalidArgumentException;
use DH\Auditor\Provider\Eloquent\Auditing\Root\RootIndexRebuilder;
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use Illuminate\Console\Command;
use Illuminate\Contracts\Console\Isolatable;

/**
 * audit:roots:rebuild, the Artisan command of the RootIndexRebuilder of the Eloquent provider, as the Doctrine
 * provider's RebuildRootsCommand.
 */
final class RebuildRootsCommand extends Command implements Isolatable
{
    protected $signature = 'audit:roots:rebuild
                            {--entity=* : Models whose entries are indexed (FQCN), all by default}
                            {--dry-run : Count the index rows without writing anything}';

    protected $description = 'Rebuild the audit root index of existing audit entries.';

    /**
     * Exit code of a run refused by --isolated: a failure, as the Doctrine provider's command.
     */
    protected $isolatedExitCode = self::FAILURE;

    protected $help = <<<'HELP'
        The <info>%command.name%</info> command indexes existing audit entries under their audit roots
        (#[AuditRoot] and the "roots" model option), for instance after adding a root to a model whose
        entries already exist.

          <info>php artisan %command.name%</info>
          <info>php artisan %command.name% --entity='App\Models\Comment' --dry-run</info>

        The diffs are replayed: a path is followed through the audit history of the models it goes through,
        as they were when each entry was written. Only belongsTo and morphTo relations can be replayed. Only
        missing rows are written and no row is ever deleted, so the command can be run again safely, and rows
        written by hand or by a "root_resolver" (which cannot be replayed) are kept. Legacy entries (schema v1)
        are not indexed. The command fails when an --entity is not audited, or when the diffs of an entry
        cannot be read (the rows of the other entries are still written). With --isolated, a run started while
        another one runs fails without doing anything.
        HELP;

    public function handle(EloquentProvider $provider): int
    {
        /** @var list<string> $entities */
        $entities = array_values(\array_map(static fn (string $entity): string => mb_ltrim($entity, '\\'), array_filter((array) $this->option('entity'), \is_string(...))));
        $dryRun = true === $this->option('dry-run');

        try {
            $results = new RootIndexRebuilder($provider)->rebuild([] === $entities ? null : $entities, $dryRun);
        } catch (InvalidArgumentException $invalidArgumentException) {
            $this->error($invalidArgumentException->getMessage());

            return self::FAILURE;
        }

        if ([] === $results) {
            $this->warn([] === $entities
                ? 'No audited model has audit roots declared by path (#[AuditRoot] or the "roots" option). Nothing to index.'
                : 'None of these models has audit roots declared by path (#[AuditRoot] or the "roots" option), or an audit table. Nothing to index.');

            return self::SUCCESS;
        }

        $rows = [];
        $skipped = 0;
        $unreadable = 0;
        foreach ($results as $auditTable => $result) {
            $rows[] = [$auditTable, $result['entries'], $result['rows'], $result['legacy'], $result['unreadable']];
            $skipped += $result['legacy'];
            $unreadable += $result['unreadable'];
        }

        $this->table(['Audit table', 'Entries', $dryRun ? 'Missing rows' : 'Rows written', 'Skipped (v1 or no transaction id)', 'Unreadable diffs'], $rows);

        if (0 < $skipped) {
            // their foreign keys are still read, so that the entries that follow them find their roots
            $this->warn(\sprintf('%d entries were skipped: they are legacy entries (schema v1), or have no transaction id. Their roots cannot be indexed.', $skipped));
        }

        if (0 < $unreadable) {
            $this->error(\sprintf('%d entries could not be read: their diffs are not valid JSON.', $unreadable));

            return self::FAILURE;
        }

        $this->info($dryRun ? 'Dry run: nothing was written.' : 'Audit root index rebuilt.');

        return self::SUCCESS;
    }
}
