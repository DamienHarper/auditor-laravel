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

The entries written before are not chained: the chain of a table starts with its first entry written afterwards.

> [!WARNING]
> On PostgreSQL, keep the `READ COMMITTED` isolation level (the default). On MariaDB 11.6 and later, set the
> `isolation_level` of the connection to `READ COMMITTED` (or `innodb_snapshot_isolation=OFF` on the server):
> in `REPEATABLE READ`, concurrent writes to a chained table fail.

## 🖋️ Sealing on a schedule

A seal is a signed checkpoint of the last entry of a table. Without seals, someone who can write to the database can
delete the last entries and rewrite the head of the chain; after a seal, they cannot do it for the sealed entries
without the signing key.

```dotenv
AUDITOR_INTEGRITY_SCHEDULE="*/10 * * * *"   # every 10 minutes
```

The schedule runs `php artisan audit:checkpoint --isolated` through the
[Laravel scheduler](https://laravel.com/docs/scheduling) (`schedule:run` from cron, or `schedule:work`). It needs the
signing key: a schedule without it throws when auditor starts. A table whose last entry is already sealed is left as
it is. A table that cannot be sealed is reported and does not stop the others, and so is a table whose checkpoint is
stored but whose `CheckpointCreatedEvent` listener failed (it is listed with its checkpoint); the command then exits
with a failure. The command can also be run by hand, for some models only:

```bash
php artisan audit:checkpoint                       # every chained table
php artisan audit:checkpoint "App\Models\Payment"  # the audit table of these models
```

To replace the signing key, list the public key of the former one in `verify_keys` (comma-separated in
`AUDITOR_INTEGRITY_VERIFY_KEYS`): the checkpoints it signed stay valid.

## 📤 Keeping the checkpoints elsewhere

The checkpoints are stored in the database too: someone holding the database and the signing key could rewrite
everything. A `CheckpointCreatedEvent` is dispatched on the events of the application after each checkpoint is
committed, to keep a copy outside of it (object storage with a retention lock, a timestamping authority…):

```php
use DH\Auditor\Event\CheckpointCreatedEvent;
use Illuminate\Support\Facades\Event;

Event::listen(function (CheckpointCreatedEvent $event): void {
    // $event->checkpoint: audit table, kind, entry id and hash, signature
});
```

A listener that fails does not undo the checkpoint: the command (or the code that made the checkpoint) gets a
`DH\Auditor\Exception\CheckpointDispatchException`, whose `$checkpoint` is the stored checkpoint, to publish again.

## ✅ Verifying

```bash
php artisan audit:verify                    # every chained table, from the start
php artisan audit:verify --from-last-seal   # only the entries written since the last seal
php artisan audit:verify --format=json      # for monitoring
```

| Argument / option   | Description                                                                              |
|---------------------|------------------------------------------------------------------------------------------|
| `models`            | Models (class names) whose audit table is verified, every chained audit table by default |
| `--from-last-seal`  | Verify the entries written after the last seal of each table only (the seal is checked)  |
| `--format`          | `text` (default) or `json`: the report alone on stdout, messages on stderr               |

The command exits with 1 when something was found. It reads the entries by pages and can run while the application
writes.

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
- [Compliance](https://damienharper.github.io/auditor-docs/auditor/compliance): what auditor covers of the usual
  requirements (GDPR, ISO 27001, PCI DSS, NIS2, DORA)
