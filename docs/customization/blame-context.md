---
description: "Record how a change was made in a Laravel application: the blame context of Artisan commands, queued jobs and AI agents, your own contexts, and reading them back."
---

# Blame Context

> **Record how a change was made: an Artisan command, a queued job, an AI agent, an import…**

A blame context is written in the `via` key of the `blame` JSON of every audit entry, next to the user. See the core
[Blame Context](https://damienharper.github.io/auditor-docs/auditor/configuration/blame-context) page for the model.

## 🧭 Pushing a context

The stack of the auditor configuration is bound in the container (`DH\Auditor\Blame\BlameContextStack`):

```php
use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;

final readonly class ProductImporter
{
    public function __construct(private BlameContextStack $blameContextStack) {}

    public function import(Batch $batch): void
    {
        $this->blameContextStack->run(
            new BlameContext('import', 'Import batch #'.$batch->id, ['file' => $batch->file]),
            function () use ($batch): void {
                // ... create or update products ...
            },
        );
    }
}
```

`run()` pops the context even when the callback throws. Under [Octane](https://laravel.com/docs/octane), the stack is
emptied at the start of every request, task and tick, so a context left behind does not leak into the next one.

## 🖥️ Artisan commands

Every command runs in a `console` context labelled with the command name: its audit entries get
`"via": {"type": "console", "label": "app:import-users"}`, and the command name is the blamed user (see
[User Provider](user-provider.md#-console-commands)). A command run with `Artisan::call()` from another one is blamed
until it ends, then the outer command again. A command run with `Artisan::call()` from an HTTP request or a queued job
is not: its changes keep the user and the context of the caller. Contexts that a command pushed and left on the stack
are dropped when it ends.

## 📨 Queued jobs

The changes a worker makes while it processes a job are blamed on the user who dispatched the job:

- When the job is dispatched, the current user (the user of the current blame context, or else the one returned by the
  user provider) is added to the hidden data of Laravel's [Context](https://laravel.com/docs/context), which travels in
  the payload of the job: its identifier, name and class, and its impersonator, if any.
- When a worker processes the job, it runs in a `queue` context labelled with the job name
  (`"via": {"type": "queue", "label": "App\\Jobs\\ImportProducts", "data": {"connection": "redis", "queue": "default"}}`)
  and the dispatcher is blamed instead of the worker command (`queue:work`), also in the contexts the job pushes and as
  the dispatcher of the jobs it dispatches. Contexts that the job pushed and left on the stack are dropped when it
  ends.

The user is stored with the job until it is processed, and in the failed jobs table if it fails. Set
[`blame_job_dispatcher`](../configuration/index.md#blame_job_dispatcher) to `false` to keep it out: jobs then still run
in a `queue` context, blamed on the worker command.

Jobs run synchronously (the `sync` connection, `dispatch_sync()`) are not affected: they keep the context and the user
of the code that dispatched them.

## 🤖 AI agents

With [Laravel AI](https://laravel.com/docs/ai-sdk), the tools of an agent run in an `agent` context: a change made by a
tool is attributed to the agent, and the person it acts for stays the blamed user. Nothing to configure: the package
listens to the tool events of `laravel/ai`.

```json
{
  "username": "julie@example.com",
  "via": { "type": "agent", "label": "SupportAgent", "data": { "tool": "RefundOrder", "call": "0197…", "run": "0197…" } }
}
```

| Key | Holds |
|---|---|
| `label` | Name of the agent: its `name()` when it can act as a tool, its short class name otherwise |
| `data.tool`, `data.call` | Name of the tool, and identifier of its call (`toolInvocationId`) |
| `data.run` | Identifier of the prompt (`$response->invocationId`), the same for all the changes its tools make, those of the sub-agents included |

- The viewer tells « Agent “SupportAgent” (for julie@example.com) changed the status… », and the `agent` origin filters
  these actions.
- The arguments of the tools are not written: they may hold personal data. The changes are in the diff.
- A queued agent (`->queue()`) blames the user who queued it, as any [queued job](#-queued-jobs).

**Agents outside of your application** (Claude, ChatGPT, an IDE…) reach it through your own MCP server
([laravel/mcp](https://laravel.com/docs/mcp)) or API, which have no such events. Push the context where the call comes
in, with the name of the client your authentication tells:

```php
use DH\Auditor\Blame\BlameContext;
use DH\Auditor\Blame\BlameContextStack;

public function handle(Request $request, BlameContextStack $stack): Response
{
    return $stack->run(
        // the name of the token (Sanctum, Passport), which an OAuth client may leave out
        BlameContext::agent($request->user()->currentAccessToken()->name ?? 'mcp', tool: 'refund-order'),
        fn (): Response => $this->refund($request),
    );
}
```

### Limits

- **A database transaction has one author.** The context in force at its first change applies to all of it. Prompt an
  agent outside of a transaction, otherwise its changes and those of your application are told as made by the same one.
- **What a job changes later is not attributed to the agent.** A job dispatched by a tool blames the user, in the `queue`
  context of the worker.
- **Agents outside of your application are not detected.** Without the context above, their changes are those of the user
  or of the API client.
- **Queries that send no model event are not audited**, in a tool as anywhere else: `Post::where(…)->update(…)`,
  `DB::table()`, `saveQuietly()`. The `UPDATE` and `DELETE` ones are with
  [`direct_queries`](../configuration/index.md#direct_queries--direct_queries_max_rows--direct_queries_unsupported--direct_queries_log_channel)
  set to `audit`, and blame the agent then.

The [limits of the attribution](https://damienharper.github.io/auditor-docs/auditor/configuration/blame-context#limits-of-the-attribution)
that do not depend on Laravel apply too: approvals, no filter by agent.

## 📖 Reading it back

```php
$entry->via; // ['type' => 'import', 'label' => 'Import batch #42', 'data' => ['file' => 'products.csv']]
```

---

## 🚀 Next Steps

- 👤 [User Provider](user-provider.md) - Custom user identification
- 📦 [Extra Data](extra-data.md) - Attach additional context to audit entries
