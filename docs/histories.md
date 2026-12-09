---
description: "Read the history of a model in a Laravel application: the HasAuditHistory trait, audit roots, cursor pages, the last change of a field and the Auditor facade."
---

# Histories

> **Show users the history of a model and who changed each field**

The Eloquent provider gathers the audit entries of a model and of the models attached to it (a post with its
comments and attachments), groups them into actions, and tells who changed a field last. This page covers what
auditor-laravel adds; the concepts are in the [auditor](https://damienharper.github.io/auditor-docs/auditor/history)
documentation.

## 🧩 The HasAuditHistory trait

```php
use DH\Auditor\Attribute\Auditable;
use DH\AuditorLaravel\Concerns\HasAuditHistory;
use Illuminate\Database\Eloquent\Model;

#[Auditable]
class Post extends Model
{
    use HasAuditHistory;
}
```

| Method | Returns |
|---|---|
| `auditHistory(array $options = [])` | A `RootQuery`: the entries of the model and of the models indexed under it, most recent first |
| `lastAuditChange(string $field, array $options = [])` | The last `Change` of the field (its creation when never changed since), or `null` |
| `lastAuditChanges(array $fields, array $options = [])` | `field => ?Change` |

The trait reads through the `Reader` of the container: the `view` role of the model and the
[`read_scope`](configuration/index.md#read_scope) option apply, and a model the current user may not view throws an
`AccessDeniedException`. A model that is not saved yet has no key and throws a `LogicException`.

## 🌳 Roots

The history of a model holds the entries of the models whose roots reach it: declare them with
[`#[AuditRoot]`](configuration/attributes.md#-auditroot) or the `roots` model option.

```php
#[Auditable]
#[AuditRoot('post')]
class Comment extends Model {}
```

Without roots, the history of a model holds its own entries only.

## 📜 Reading the history

`auditHistory()` returns the root query of the model, read by cursor pages:

```php
use App\Models\Post;
use DH\Auditor\History\ChangeExtractor;
use DH\Auditor\History\HistoryGrouper;
use Illuminate\Http\Request;

public function history(Request $request, Post $post)
{
    $page = $post->auditHistory()->fetch(20, $request->query('after'));
    $grouper = new HistoryGrouper(extractor: new ChangeExtractor([Post::class => ['title', 'status']]));

    return view('posts.history', [
        'items' => $page->group($grouper),   // list<HistoryItem>: one action per transaction
        'next' => $page->hasMore ? $page->lastCursor : null,
    ]);
}
```

Its options narrow the history:

| Option | Description |
|---|---|
| `include` | FQCNs of the models to read (all by default) |
| `paths` | Root paths to keep (all by default; the entries of the root itself are then left out) |
| `self` | Whether to read the entries of the root itself (`true` by default) |
| `type`, `blame_id`, `changed_field`, `blame_origin` | Same as `createQuery()` |

```php
$post->auditHistory(['include' => [Comment::class]])->count();   // changes of its comments
```

`RootQuery` also has `fetchTransactions()` (pages of transactions), `iterate()`, `count()` and `countTransactions()`.

Only the `view` role of the root is checked: reading the history of a model gives access to the entries of the
models indexed under it. Use `read_scope` to restrict what can be read, for instance to the current tenant.

## 🔎 Last changes

```blade
@php($change = $post->lastAuditChange('title'))
@if ($change)
    Title: {{ $change->getValue('title') }}, changed by {{ $change->entry->username ?? 'system' }}
    {{ \Illuminate\Support\Carbon::instance($change->entry->createdAt)->diffForHumans() }}
@endif
```

For a field never changed, the change is the creation of the model, which holds the requested fields: read the value
with `$change->getValue($field)` and its label with `$change->getLabel($field)`. For a JSON field changed since,
`getValue()` returns the deep diff tree (`$change->kind` is `ChangeKind::Json`): do not print it as is.

## 🔌 The Auditor facade

The `Auditor` facade is the `Reader` of the container. Besides `createQuery()` and the field reads, it reads roots and
criteria across the audit tables:

```php
use DH\Auditor\Reader\EntryCriteria;
use DH\AuditorLaravel\Facades\Auditor;

Auditor::createRootQuery(Post::class, $post->id, ['self' => false])->fetch(20);
Auditor::getReadableEntities();   // the audited models the current user may view, sorted
Auditor::find(new EntryCriteria(entities: [Post::class, Comment::class], blameIds: ['42']), 50);
```

`find()` implements the `AuditReaderInterface` of the core: a cursor page (`EntryPage`) of the entries matching the
criteria, most recent first. Without `entities`, it reads the models the current user may view; a model of
`entities` that the user may not view throws an `AccessDeniedException`.
