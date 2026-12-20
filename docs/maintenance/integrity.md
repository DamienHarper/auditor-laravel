---
description: "Make the audit tables of a Laravel application tamper-evident: hash chain, signed checkpoints sealed on a schedule, audit:verify, and GDPR erasure without breaking the chain."
---

# Integrity

> **Find out whether an audit entry was modified, deleted or inserted after it was written**

With `integrity` on, the Eloquent provider chains each entry of an audit table to the previous one by a SHA-256
hash, in the transaction that writes them, and checkpoints signed with an Ed25519 key seal the end of each chain.
`php artisan audit:verify` reads the chains back and reports what does not match. It is **off by default**: the
[Eloquent provider page](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/integrity)
explains how it works, its cost and the database requirements (isolation level). Turn it on for the tables
whose history is evidence: see [When to use it](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-when-to-use-it).

## 🔗 Enabling it

```bash
php artisan audit:integrity:keygen
```

The command prints a key pair: keep the secret key in the environment of the application, and the public key
wherever the logs are verified.

```dotenv
AUDITOR_INTEGRITY_SIGNING_KEY=…
```

```php
// config/auditor.php
'entities' => [
    App\Models\Invoice::class => ['integrity' => true],    // chained
    App\Models\Payment::class => ['integrity' => true],
    App\Models\Session::class => [],                       // audited, not chained
],

'integrity' => [
    'enabled' => env('AUDITOR_INTEGRITY', false),
    'signing_key' => env('AUDITOR_INTEGRITY_SIGNING_KEY'),
    'verify_keys' => env('AUDITOR_INTEGRITY_VERIFY_KEYS', []),
    'checkpoint' => [
        'schedule' => env('AUDITOR_INTEGRITY_SCHEDULE'),
    ],
],
```

`#[Auditable(integrity: true)]` on the class does the same. To chain every audited model instead, set
`AUDITOR_INTEGRITY=true`, and opt a model out with `'integrity' => false` in its options. Then add the columns and
tables (`migrate` does it too, unless `update_schema_on_migrate` is off):

```bash
php artisan audit:schema:update
```

The entries written before are not chained: the chain of a table starts with its first entry written afterwards
(`audit:verify` reports them as a notice). To chain them too, see [Adopting existing entries](#-adopting-existing-entries).

> [!WARNING]
> On PostgreSQL, keep the `READ COMMITTED` isolation level (the default). On MariaDB 11.6 and later, set the
> `isolation_level` of the connection to `READ COMMITTED` (or `innodb_snapshot_isolation=OFF` on the server):
> in `REPEATABLE READ`, concurrent writes to a chained table fail.

## ✍️ Sealing on a schedule

A seal is a signed checkpoint of the last entry of a table. Without seals, someone who can write to the database can
delete the last entries and rewrite the head of the chain; after a seal, they cannot do it for the sealed entries
without the signing key.

```dotenv
AUDITOR_INTEGRITY_SCHEDULE="*/10 * * * *"   # every 10 minutes
```

The schedule runs `php artisan audit:checkpoint --isolated` through the
[Laravel scheduler](https://laravel.com/docs/scheduling) (`schedule:run` from cron, or `schedule:work`). It needs the
signing key: a schedule without it throws when auditor starts. A table whose last entry is already sealed is left as
it is. A table that cannot be sealed is reported (listed as `not sealed`, its earlier checkpoints still timestamped and
copied to `anchor.path`) and does not stop the others, and so is a table whose checkpoint is
stored but whose `CheckpointCreatedEvent` listener failed (it is listed with its checkpoint); the command then exits
with a failure. The command can also be run by hand, for some models only:

```bash
php artisan audit:checkpoint                       # every chained table
php artisan audit:checkpoint "App\Models\Payment"  # the audit table of these models
```

To replace the signing key, list the public key of the former one in `verify_keys` (comma-separated in
`AUDITOR_INTEGRITY_VERIFY_KEYS`): the checkpoints it signed stay valid.

## ⏰ Timestamping the checkpoints

A timestamp authority outside the application proves that each checkpoint existed at a date, whatever the clock or
the key of the application. List RFC 3161 authorities in `timestamp.authorities` (a qualified authority gives the date
a legal presumption of accuracy under eIDAS), with the root certificates their tokens are verified with:

```dotenv
AUDITOR_INTEGRITY_TIMESTAMP_AUTHORITIES=https://freetsa.org/tsr            # comma-separated
AUDITOR_INTEGRITY_TIMESTAMP_CERTIFICATES=/etc/auditor/tsa/freetsa-cacert.pem
```

```php
// config/auditor.php
'timestamp' => [
    'authorities' => [
        'https://freetsa.org/tsr',
        ['url' => 'https://tsa.example.com/tsr', 'policy' => '1.2.3.4', 'name' => 'example'],
        ['class' => App\Integrity\MyTimestampAuthority::class],   // any TimestampAuthorityInterface
    ],
    'trusted_certificates' => [base_path('config/tsa/freetsa-cacert.pem')],
    'untrusted_certificates' => [],
],
```

A relative certificate path (`config/tsa/freetsa-cacert.pem`) is resolved against the base path of the application,
never the working directory of the process.

`audit:checkpoint` (scheduled or by hand) then timestamps each checkpoint by each authority, the earlier checkpoints
that one of them missed included: an authority that is down is reported (exit code 1), the seal stays, the next run
tries again. The authorities given by URL use the PSR-18 client bound in the container (give it timeouts: an
authority that never answers would hold the seal), Guzzle otherwise, with a timeout of 10 seconds to connect and 30
for the request. They are
checked at boot (a class that is not an authority, no PSR-18 client), and built at their first use, by a seal: the
requests and the other commands build none. One that cannot be built then (the container cannot resolve it) is
reported as an authority that fails, and does not stop the others. Only the checkpoints that verify are timestamped:
the others are reported too (run `audit:verify`).
`audit:verify` checks every token (signature, certificate chain, message imprint) and prints the date of the latest.
See [Timestamps](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/integrity#-timestamps).

## 📌 Keeping the checkpoints elsewhere

The checkpoints are stored in the database too: someone holding the database and the signing key could delete the
last ones, then rewrite what they sealed. A copy outside of the database finds it. With `anchor.path`, each checkpoint
is appended, once committed, to a file (one JSON object per line): put it on a write-once storage, or commit it to a
Git repository. `anchor.publishers` lists other classes implementing
`DH\Auditor\Integrity\Anchor\CheckpointPublisherInterface` (an S3 bucket with Object Lock, a transparency log…),
built by the container:

```dotenv
AUDITOR_INTEGRITY_ANCHOR=/mnt/worm/audit-checkpoints.ndjson
```

Create the file once, empty, when you set the copy up: a checkpoint is never appended to a file that does not exist,
so that a copy that was deleted fails the next seal instead of being started again:

```bash
touch /mnt/worm/audit-checkpoints.ndjson
php artisan audit:verify --anchor=/mnt/worm/audit-checkpoints.ndjson
```

Every checkpoint of the copy must be in the database, unchanged. A relative `anchor.path` is resolved against the base
path of the application, so that the web requests, the workers and the commands write to the same file. The copy is
made before the listeners of the application, so that one of them that fails does not skip it; its failure is thrown
after them (a publisher that cannot be built only fails itself), so that it does not skip them either. A publication
that fails is reported and fails the seal; the next `audit:checkpoint` appends the checkpoints missing from the file to
it, those of the tables sealed before `anchor.path` was set included. A file that does not exist is not written again
from the database (a warning is reported). The other publishers get each checkpoint once: republish one they missed yourself
(`$publisher->publish($checkpoint)`, from `IntegrityManager::getCheckpoints()`).

A `CheckpointCreatedEvent` is dispatched on the events of the application after each checkpoint is committed, for any
other use:

```php
use DH\Auditor\Event\CheckpointCreatedEvent;
use Illuminate\Support\Facades\Event;

Event::listen(function (CheckpointCreatedEvent $event): void {
    // $event->checkpoint: audit table, kind, entry id and hash, signature
});
```

A publisher or a listener that fails does not undo the checkpoint: the command (or the code that made the checkpoint)
gets a `DH\Auditor\Exception\CheckpointDispatchException`, whose `$checkpoint` is the stored checkpoint, to publish
again.

## 📥 Adopting existing entries

An application that already has audit tables can chain their entries too, once `integrity` is on for them:

```bash
php artisan audit:integrity:adopt --dry-run   # what would be chained
php artisan audit:integrity:adopt --seal      # chain, then seal right away
```

| Argument / option | Description                                                                          |
|-------------------|--------------------------------------------------------------------------------------|
| `models`          | Models (class names) whose audit table is adopted, every chained audit table by default |
| `--batch-size`    | Entries chained (or unchained, with `--abandon`) per transaction (1000)              |
| `--seal`          | Seal each adopted table right away (needs the signing key)                           |
| `--dry-run`       | Count the entries to chain, change nothing                                           |
| `--abandon`       | Abandon the adoption in progress: the old entries it chained are unchained again     |

It chains the old entries in id order, by batches while the application keeps writing, then links the entries chained
since the activation after them. It freezes those entries as they are when it runs: a change made before proves
nothing. It is refused once a table has a checkpoint: run it right after enabling `integrity`, before the first
scheduled seal. Until it is finished, the seals, prunes and redactions of
the table are refused (`audit:clean` cleans the other tables, then exits with 1) and `audit:verify` fails with the `adoption_in_progress` notice: if it is interrupted, run it
again, it goes on where it stopped; if it cannot finish, `--abandon` puts the old entries out of the chain again, from
the last one down, by batches (the writes to the table wait for one batch at a time; an interrupted abandon goes on when
it runs again). The link of the entries chained since the activation locks the writes to the table while it rewrites
them: adopt right after enabling `integrity`, while they are few. See
[Adopting existing entries](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/integrity#-adopting-existing-entries).

## ✅ Verifying

```bash
php artisan audit:verify                    # every chained table, from the start
php artisan audit:verify --from-last-seal   # only the entries written since the last seal
php artisan audit:verify --format=json      # for monitoring
php artisan audit:verify --no-record        # without storing a verification record
```

| Argument / option   | Description                                                                              |
|---------------------|------------------------------------------------------------------------------------------|
| `models`            | Models (class names) whose audit table is verified, every chained audit table by default |
| `--from-last-seal`  | Verify the entries written after the last seal of each table only (the seal is checked)  |
| `--anchor`          | File of an anchored copy of the checkpoints to compare with (`anchor.path`)              |
| `--dispatch-events` | Dispatch a `ChainVerifiedEvent` per table (the scheduled run does)                       |
| `--no-record`       | Do not store a verification record of each table                                         |
| `--format`          | `text` (default) or `json`: the report alone on stdout, messages on stderr               |

The command exits with 1 when something was found. It reads the entries by pages and can run while the application
writes. A copy that does not exist (not created yet) is fine for the tables without checkpoints; a copy that cannot be
read, or that does not exist although a table has checkpoints, is an `anchor_unavailable` violation of each table
verified without it (in the report, the JSON and the `ChainVerifiedEvent`). A table that cannot be verified does not stop the others:
it is reported on stderr and gets a report holding an `unverifiable` violation (in the JSON and the
`ChainVerifiedEvent`, so that the alerts fire). A listener of `ChainVerifiedEvent` that fails does not stop the others
either: it is reported on stderr, and the command exits with 1.

Each result is stored as a verification record in the `audit_verification` table (signed with `signing_key`; see
[Verification records](https://damienharper.github.io/auditor-docs/auditor/concepts/integrity#-verification-records)),
which the [viewer](../viewer/index.md#-integrity) shows, and given to the listeners as `$event->record`. A record that
cannot be stored (the table not created yet: run `audit:schema:update`) is reported on stderr and the command exits
with 1, once every table is verified; in the JSON, `recorded` tells it for each table and for the run (`null` with `--no-record`). `--no-record` stores nothing, for a database user that may only read, or a host
that has the verify keys but not the signing key: with a key, only the signed records are read, so such a host cannot
record a verification. Run the verifications where the signing key is.

`verify.schedule` runs it through the Laravel scheduler (`audit:verify --dispatch-events`, with `--anchor` when
`anchor.path` is set, `--from-last-seal` with `verify.from_last_seal`, `--no-record` when `verify.record` is false):
listen to `ChainVerifiedEvent` to alert. On a host that has `verify_keys` but no `signing_key`, a run that records fails: run the scheduler
where the signing key is, or set `verify.record` to false there.

```dotenv
AUDITOR_INTEGRITY_VERIFY_SCHEDULE="0 3 * * *"   # every night
```

```php
use DH\Auditor\Event\ChainVerifiedEvent;
use Illuminate\Support\Facades\Event;

Event::listen(function (ChainVerifiedEvent $event): void {
    if (!$event->report->isValid()) {
        // a notification, a ticket, a page: $event->report->auditTable, ->getViolations()
    }
});
```

## 🧹 Retention and erasure

`audit:clean`, the retention policies and the [scheduled pruning](retention.md#-scheduled-pruning) delete only the start of a chained
table, and record it in a `prune` checkpoint: the chain stays verifiable.

Personal data in an entry can be erased without breaking the chain: change the entry, then record the redaction with
the provider's `IntegrityManager`. `audit:verify` then counts the entry as redacted instead of modified.

```php
use DH\Auditor\Provider\Eloquent\EloquentProvider;
use DH\Auditor\Provider\Eloquent\Persistence\Integrity\IntegrityManager;
use Illuminate\Support\Facades\DB;

DB::table('invoices_audit')->where('id', $id)->update(['blame' => null, 'blame_id' => null]);
new IntegrityManager(app(EloquentProvider::class))->recordRedaction('invoices_audit', $id);
```

## 🚀 Next Steps

- [Configuration](../configuration/index.md#integrity): the `integrity` options
- [Retention](retention.md): pruning the audit tables
- [Integrity in production](https://damienharper.github.io/auditor-docs/auditor/guides/integrity-in-production): the rollout, step by step, and the [Integrity FAQ](https://damienharper.github.io/auditor-docs/auditor/guides/integrity-faq)
- [Compliance](https://damienharper.github.io/auditor-docs/auditor/compliance): what auditor covers of the usual
  requirements (GDPR, CNIL, ANSSI, ISO 27001, PCI DSS, NIS2, DORA, eIDAS)
