---
description: "Let AI assistants read the audit log of a Laravel application through a read-only MCP server: php artisan audit:mcp over stdio, the /audit/mcp endpoint, access control and privacy."
since: "1.1"
---

# MCP Server

> **Let an AI assistant read your audit log, without letting it write anything**

The package can run the read-only [Model Context Protocol](https://modelcontextprotocol.io) server of
[`damienharper/auditor-mcp`](https://github.com/DamienHarper/auditor-mcp) on top of the Eloquent provider, as
[auditor-bundle](https://github.com/DamienHarper/auditor-bundle) does for Symfony: same tools, same options. An MCP
client (Claude Desktop, Claude Code, an IDE…) can then answer questions such as "who changed the price of this product
last week?" or "what happened to order 42 and its lines?" from your audit tables.

The server reads through the same `Reader` as the viewer: the `view` roles of the models, the `read_scope` callable and
`#[Mask]` apply, and it never writes.

## 📦 Installation

```bash
composer require damienharper/auditor-mcp
# only for the HTTP endpoint:
composer require symfony/psr-http-message-bridge nyholm/psr7
```

```dotenv
AUDITOR_MCP_ENABLED=true          # registers the audit:mcp command
```

Or in `config/auditor.php`, `'mcp' => ['enabled' => true]`. Enabling the server without the package throws when the
application boots.

## 📋 Tools

| Tool | What it returns |
|---|---|
| `list_audited_entities` | The audited models the current user can read |
| `get_entity_history` | The history of one object (`entity`, `id`), and on its first page whether it is deleted now |
| `get_root_history` | The history of a business object and of the models attached to it (audit roots) |
| `get_transaction` | Every entry written by one database transaction |
| `search_entries` | Entries across models: by user, types, changed fields, dates, origin, impersonation, field values, extra data |
| `diff_between` | The net change of each field of an object between two dates, or between two of its actions (`fromTransaction`, `toTransaction`) |
| `count_entries` | The number of entries and actions matching the same filters, per model and, with `byDay`, by day |

The history and search tools share their filters:

| Filter | Keeps the changes… |
|---|---|
| `types`, `fields`, `userIds` | of these operations, that changed one of these fields, made by these users |
| `since`, `until` | made in the period (ISO 8601, `until` excluded) |
| `origins` | made from `http` (a web request of an authenticated user), `console` (an Artisan command) or `system` (a queued job, an anonymous request…); `messenger` is the origin of Symfony workers |
| `anonymous` | made without user |
| `impersonated`, `impersonatorId` | made while a user impersonated another one, or this one (see `impersonator_resolver`) |
| `values` | that changed fields from or to values (`[{"field": "status", "value": "cancelled"}]`, `"side": "old"` for the old value), all must match |
| `extraData` | whose extra data holds these values (`{"route": "orders.cancel"}`), only with `expose_extra_data` |

Each result holds a text (one readable phrase per action, from the same translations as the viewer, in the locale of
the application) and structured data (the entries with their `origin`, `has_more`, `next_cursor`). Lists are paged with
cursors, most recent first. Models can be named by their FQCN or, when it is unique, by their short name.

> [!NOTE]
> The filters on the impersonator, the field values and the extra data need a database with JSON search (MySQL 5.7+,
> MariaDB 10.2.3+, PostgreSQL 9.4+, SQLite 3.38+), like the `fields` filter.

## 🖥️ Local use: `audit:mcp` (stdio)

```bash
php artisan audit:mcp --user=jane@example.com
php artisan audit:mcp --user=42 --guard=admin
```

- `--user` (`-u`) is an email, or the id of the user, found by the user provider of the guard (`--guard`, the default
  guard by default). The server reads as that user: model `view` roles (Gate abilities) and the read scope see them.
- Without `--user`, only the models that declare no `view` role can be read.
- The process speaks JSON-RPC on its standard output: errors go to the error output, and the messages of the MCP SDK to
  the `log_channel` option, if any.

Client configuration (Claude Desktop, Claude Code `.mcp.json`…):

```json
{
    "mcpServers": {
        "audit": {
            "command": "php",
            "args": ["/path/to/project/artisan", "audit:mcp", "--user=jane@example.com", "--env=production"]
        }
    }
}
```

> [!WARNING]
> Whoever can run this command can read as any user: keep it for people who already have shell access to the
> application.

## 🌐 Remote use: the HTTP endpoint

```php
// config/auditor.php
'mcp' => [
    'enabled' => true,
    'http'    => [
        'enabled'          => env('AUDITOR_MCP_HTTP_ENABLED', false),
        'middleware'       => ['api'],          // default
        'guard'            => 'sanctum',        // default; null: the default guard
        'required_ability' => 'useAuditMcp',    // default: null, see below
    ],
],
```

The endpoint is `/audit/mcp` (`mcp` under the [`viewer.prefix`](../configuration/index.md#viewerprefix), route
`auditor.mcp`), whether the viewer is enabled or not. It accepts `GET`, `POST` and `DELETE` and uses the Streamable HTTP
transport without session, so each request can be served by any PHP worker (Octane included). It answers `404` while
auditor is disabled.

The client is authenticated by the `guard` option, a token guard: the endpoint has no session, and the `web` group
would refuse its requests without CSRF token. The endpoint checks the guard itself rather than through an `auth`
middleware, so that a client without credentials always gets the `401` with `WWW-Authenticate: Bearer` that MCP clients
look for (the `auth` middleware answers without it, or redirects to a login page). The `middleware` option runs before
(throttling, for instance: `['api', 'throttle:api']`).

The endpoint answers `401` with `WWW-Authenticate: Bearer` when no user is authenticated, and `403` (without that
header: other credentials of the same user would not help) when the user does not pass the `required_ability`
[Gate](https://laravel.com/docs/authorization#gates) ability. With `required_ability` set to null, the
[`viewAudit`](../viewer/index.md#the-viewaudit-gate) ability of the viewer applies when your application defines it, and
any authenticated user is accepted otherwise. The server then reads as that user, whose guard becomes the default one:
model `view` roles and the read scope see them.
[Sanctum](https://laravel.com/docs/sanctum#api-token-authentication) personal access tokens fit MCP clients:

```php
// app/Providers/AppServiceProvider.php
Gate::define('useAuditMcp', fn (User $user): bool => $user->tokenCan('audit:read'));

// a token for the client
$token = $user->createToken('mcp', ['audit:read'])->plainTextToken;
```

```json
{
    "mcpServers": {
        "audit": {
            "type": "http",
            "url": "https://example.com/audit/mcp",
            "headers": { "Authorization": "Bearer <token>" }
        }
    }
}
```

With another guard (Passport, a custom token guard), set its name: `'guard' => 'api'`.

> [!WARNING]
> The endpoint checks no `Origin` nor `Host` header: serve it over HTTPS, behind your authentication, on the hosts you
> trust (the `TrustHosts` middleware).

## 🔒 Privacy options

Audit entries hold personal data. Everything an MCP client reads ends up in a conversation with a model, so the server
returns less than the viewer by default:

```php
'mcp' => [
    'enabled'           => true,
    'default_limit'     => 20,      // entries per page when the client asks for none
    'max_limit'         => 100,     // most entries per page
    'max_diff_entries'  => 500,     // most entries diff_between reads for one comparison
    'max_value_length'  => 500,     // longer strings are truncated (0: never)
    'expose_ip'         => false,   // IP address of the blame
    'expose_username'   => true,    // false: users are shown as "user #<id>"
    'expose_extra_data' => false,   // extra data of the entries
    'redacted_fields'   => [        // values replaced with "[redacted]", the change itself is kept
        'email',                            // in every model
        'App\Models\User::phone',           // in one model
    ],
    'value_search'      => true,    // false: the "values" filter is refused
    'log_channel'       => env('AUDITOR_MCP_LOG_CHANNEL'),   // messages of the MCP SDK (null: not logged)
],
```

Redaction happens before anything reads the entries, so the phrases never leak a redacted value. Fields marked
`#[Mask]` are already masked in the audit tables.

Searching by value tells a value even when it is not returned ("which users had this email?"): the `values` filter is
refused on a redacted field (of any model searched, its subclasses included), `extraData` unless `expose_extra_data` is
on, and both on a string longer than `max_value_length`. Set `value_search` to `false` to refuse every value search.

Values read from the environment are accepted (`"50"`, `"off"`); a limit below its minimum, `max_limit` below
`default_limit`, an unreadable switch or a list that is not one throw when the application boots.

## 🔌 Without the package

`damienharper/auditor-mcp` reads through the core `DH\Auditor\Reader\AuditReaderInterface`: any reader implementing it
(such as the Eloquent provider's `Reader`) can be served by `AuditorMcpServer`. See the README of the package.

## 🚀 Next Steps

- 👁️ [Viewer](../viewer/index.md) - Model roles, the read scope and the phrases the server shares
- ⚙️ [Configuration](../configuration/index.md#mcp) - Every option of `config/auditor.php`
