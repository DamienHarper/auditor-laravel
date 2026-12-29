---
description: "Find out why a change of an Eloquent model is not audited in a Laravel application: the audit:doctor command, the auditor tab of Laravel Debugbar, what auditor cannot see, and the usual reasons."
---

# Troubleshooting

> **Why is this change not audited?**

Two tools answer that question: `audit:doctor` checks the setup, and the tab of Laravel Debugbar tells what became of the
changes of one request. What no setup can audit is listed in [Limitations](#-limitations).

## 🩺 The `audit:doctor` Command

```bash
php artisan audit:doctor                      # the whole setup
php artisan audit:doctor 'App\Models\Post'    # one model, column by column
php artisan audit:doctor Post                 # its short name is enough when it is unique
```

It tells what to do about each problem, and writes nothing to the database. Run it in the environment that has the
problem: the configuration and the caches differ from one to another.

| Check | Problems reported |
|---|---|
| Model discovery | Directories of [`discover`](configuration/index.md#discover) that do not exist, models that cannot be loaded, list of the discovered models cached before a model was marked, configuration cached before `config/auditor.php` changed |
| Setup of the provider | Auditing disabled, model events muted, connections whose transactions auditor does not hear, `#[Auditable]` not imported or on a model outside of `discover`, unknown columns, many-to-many relations without `->using()`, audit tables missing or not up to date (see [every check](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/troubleshooting#-the-doctor)) |

An **error** means that changes are not audited or cannot be written, a **warning** that some are likely left out by
mistake, a **note** recalls a choice of the configuration. The command exits with `1` on an error, or when the given
model is not audited: it can guard a deployment.

```yaml
- run: php artisan audit:doctor
```

With a model, it also tells whether each column and each many-to-many relation is audited and why not, and the date of
the last entry. The problems that only concern other models are then left out.

> [!NOTE]
> What the command cannot tell:
>
> - **The code that makes the changes** is not read: see [Limitations](#-limitations), and use the tab below.
> - **The models it lists** are those of the `discover` directories, plus the ones marked `#[Auditable]` anywhere in
>   `app/`. Elsewhere (a package, a `modules/` directory), a model is only known when `entities` lists it, or when you give
>   its class name.
> - **It loads the classes** of the `discover` directories that extend another one, audited or not, and calls the methods
>   typed `BelongsToMany` or `MorphToMany` on a new model to read their pivot class. A relation without return type is not
>   checked.
> - **The rights of the database user** on the audit tables are not tried.
> - **Another process** may run with another configuration: a queue worker or Octane started before the last deployment.
> - A change of `.env` made after `config:cache` is not detected, only one of `config/auditor.php`.

## 🔎 The Tab of Laravel Debugbar

With [Laravel Debugbar](https://github.com/fruitcake/laravel-debugbar) 4 installed and enabled, each request has an
**Auditor** tab. There is nothing to configure:

```bash
composer require --dev fruitcake/laravel-debugbar
```

It lists the writes of the request, with the line of your code each one comes from:

| Label | Meaning |
|---|---|
| `audited` | An audit entry tells the change, with the names of its fields; for a query audited by [`direct_queries`](configuration/index.md#direct_queries--direct_queries_max_rows--direct_queries_unsupported--direct_queries_log_channel), the number of rows it changed |
| `ignored` | The configuration or the application explains that there is none: the model is not audited, none of the changed fields is, the transaction was rolled back or is still open, a [touched](https://laravel.com/docs/eloquent-relationships#touching-parent-timestamps) model… |
| `warning` | An entry is probably missing by mistake: `saveQuietly()` or `withoutEvents()`, a query on the table of an audited model, a many-to-many relation without `->using()`, the extra columns of a pivot, an observer that returned `false`, a query that `direct_queries` could not audit |

To turn the tab off, set `'auditor' => false` in the `collectors` of `config/debugbar.php`.

> [!NOTE]
> What the tab does not show:
>
> - The values: only the names of the changed fields. The queries are shown without their bindings, but a value written in
>   the SQL itself appears.
> - Whether an entry was really written: a change is `audited` once its entry is dispatched. When writing it fails, the
>   exception reaches your code; the change is then shown as rolled back if it was made in a transaction, and stays
>   `audited`, without entry, otherwise.
> - What a query changed: it shows that the query ran, even when it matched no row. When `direct_queries` audits it, it
>   shows how many rows it changed, not which ones.
> - The statements that do not begin with `INSERT INTO`, `REPLACE INTO`, `UPDATE` or `DELETE FROM`: a `TRUNCATE`, or a
>   statement that begins with a `WITH` clause.
> - The queries on the tables of the models that are not audited, nor those that write to a pivot table without going
>   through its relation.
> - The writes after the first 1,000 of a request: it says how many are left out.
> - The writes of a request, a command or a job that Debugbar does not collect: it records nothing by itself, and nothing
>   is registered without Debugbar.
>
> A write made from a file under a `vendor/` directory is attributed to the code of the application that called it.

## 💡 Usual Reasons

| What happens | What to do |
|---|---|
| A model was just marked, and is not audited in production | Run `php artisan optimize`, or `auditor:cache`: the list of the discovered models is cached |
| `#[Auditable]` is there, and ignored | Import it: `use DH\Auditor\Attribute\Auditable;`. PHP ignores an attribute whose class does not exist |
| The model is outside of `app/Models` | Add its directory to [`discover`](configuration/index.md#discover), or list it in [`entities`](configuration/index.md#entities) |
| A subclass of an audited model is not audited | Mark it too: neither `#[Auditable]` nor `entities` applies to subclasses |
| The changes of a many-to-many relation are missing | Add a [pivot class](getting-started/quick-start.md#-many-to-many-relations) |
| Only the changes of one model are missing, and it has an observer | Its methods `created()`, `updated()` and `deleted()` must not return `false` |
| Saving a model fails since it is audited | Its audit table is missing: `php artisan audit:schema:update` |
| Nothing is audited in the jobs after a deployment | `php artisan queue:restart` (`octane:reload` with Octane) |
| Nothing is audited in the seeders | The `WithoutModelEvents` trait mutes the events |
| A query fails with an `UnauditableQueryException` | `direct_queries` is `audit` and the query cannot be audited: its message tells why. Rewrite it, or set `direct_queries_unsupported` to `log` |

## ⚠️ Limitations

auditor hears the **events of the models**. A change that fires none is not audited. Only the first two lines, `insert()`
and `upsert()` aside, the models deleted by `MassPrunable` and the timestamps of the touched parents can be, with
[`direct_queries`](configuration/index.md#direct_queries--direct_queries_max_rows--direct_queries_unsupported--direct_queries_log_channel)
set to `audit` (off by default):

| Not audited | Instead |
|---|---|
| Query builder statements: `Post::query()->update([…])`, `$post->comments()->delete()`, `insert()`, `upsert()`, raw SQL | Load the models and save (or delete) each one, or `direct_queries` (`UPDATE` and `DELETE` only) |
| `saveQuietly()`, `updateQuietly()`, `deleteQuietly()`…, `Model::withoutEvents()`, the `WithoutModelEvents` trait | The methods that fire the events |
| `attach()`, `detach()`, `sync()`, `toggle()` on a relation without `->using()` | A [pivot class](getting-started/quick-start.md#-many-to-many-relations) |
| The extra columns of a pivot (`updateExistingPivot()`), with or without `->using()` | A model of its own for the pivot table |
| Models deleted by `MassPrunable` | `Prunable`, which deletes them one by one |
| The timestamps of the parents a model touches (`$touches`) | |
| What the database does by itself: `ON DELETE CASCADE`, triggers | Delete the related models from a `deleting` listener |
| A change after an observer returned `false` from `created()`, `updated()` or `deleted()` | Return nothing from these methods |

The other limits (composite keys, table prefix of a Laravel connection, connections without events, connection lost during
a transaction) are listed in the
[limitations of the Eloquent provider](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/providers/eloquent/#-limitations).
