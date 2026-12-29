---
description: "Upgrade notes of auditor-laravel between minor versions: dependencies, behaviour changes of the viewer and of the configuration."
---

# Upgrading

> **What changes between minor versions of auditor-laravel**

## ⬆️ Upgrading to 1.4

1.4 needs `damienharper/auditor-eloquent-provider` 1.4 and `damienharper/auditor` 5.4, and no schema change. The tools
of the MCP server filter the `agent` origin with `damienharper/auditor-mcp` 1.2.

- **AI agents**: with `laravel/ai`, the changes made by the tools of an agent are written in an `agent` blame context
  (see [AI agents](customization/blame-context.md#-ai-agents)); the blamed user does not change. Their origin is
  `BlameOrigin::Agent`, no longer the web request: a `match` on the origin needs that case, or a `default` arm.
- **Viewer**: the author of such an action is told as "Agent “support” (for alice)". `$auditor->author($item)` returns
  that text, and `$auditor->user($item)` the name of the user alone: use the latter in an overridden
  `audit/user.blade.php`.
- **Reverts**: `php artisan audit:revert` puts back what an action changed. The viewer does it too once
  [`viewer.revert_ability`](viewer/index.md#-reverting-an-action) is set; it stays read-only otherwise. An overridden
  `audit/transaction.blade.php` needs the button (`$canRevert`). Republish the assets
  (`php artisan vendor:publish --tag=auditor-assets --force`): `app.css` changed.
- **`audit:doctor`** explains why changes are not audited, and exits with `1` when some cannot be (see
  [Troubleshooting](troubleshooting.md)).
- **Laravel Debugbar** 4, when it is installed, gets an **Auditor** tab: the writes of the request, and why some are not
  audited. `'auditor' => false` in the `collectors` of `config/debugbar.php` turns it off.
- **Direct queries**: [`direct_queries`](configuration/index.md#direct_queries--direct_queries_max_rows--direct_queries_unsupported--direct_queries_log_channel)
  reports (`warn`) or audits (`audit`) the `INSERT`, `UPDATE` and `DELETE` queries that fire no model event. Off by default.
  The entries it writes carry an `SQL` badge in the viewer: a view that overrides `history/partials/origin.blade.php` or
  `audit/compare.blade.php` can include `auditor::history.partials.direct`.
- The Eloquent provider fixes the entries that were missing, written twice or written for changes never committed in a few
  cases (see its
  [upgrade notes](https://damienharper.github.io/auditor-docs/auditor-eloquent-provider/upgrade)).

## ⬆️ Upgrading to 1.3

No schema change. Republish the assets of the viewer (`php artisan vendor:publish --tag=auditor-assets
--force`, or `php artisan auditor:install`): `app.css` and `viewer.js` changed.

- **Viewer**: [`viewer.layout`](configuration/index.md#viewerlayout) names the view the pages extend, to show the viewer
  inside the layout of the application without overriding a view of the package. A script loaded with
  `data-dh-auditor-theme="host"` leaves the color scheme to that layout, and `--dh-header-height` is the height of the
  header under which the sub-header of a page sticks (see [Custom Layout](viewer/index.md#custom-layout)). A page of
  `audit/` that you override keeps the layout it names: for these two options to apply to it, replace
  `@extends('auditor::layout')` with `@extends($auditor->layout())`, and `dh:sm:top-16` with
  `dh:sm:top-(--dh-header-height)`.
- **Viewer**: [`viewer.domain`](configuration/index.md#viewerdomain) limits the viewer, the export and the MCP endpoint
  to a domain.
- **`<x-auditor::history>`** in a Livewire component: once Livewire had rendered it again, its "Older" link led to the
  endpoint of Livewire. It leads to the page of the reader; see [Pages](histories.md#pages) to follow it in place.
- **`viewer.page_size`** also applies to `<x-auditor::history>` while the viewer is disabled (50 actions before).
- **Viewer cache**: [`viewer.cache`](configuration/index.md#viewercache) (`enabled`, `store`, `ttl`) sets the cache of
  the action counts, the filter lists and the activity graph. It replaces `viewer.activity_graph.cache`, still read for
  the keys that `viewer.cache` leaves out: a published `config/auditor.php` works as is. With the activity graph
  disabled, the counts and the filter lists are now cached too, 5 minutes by default, instead of being computed on every
  page load: set `'cache' => false` to keep them live. Each database now has its own cached
  values: an application that switches databases (one per tenant) no longer reads the counts and the user names of one
  in another, as it could with the activity graph on. A store left under `activity_graph.cache` with the graph disabled
  is now used, so it must exist.

## ⬆️ Upgrading to 1.2

1.2 needs `damienharper/auditor-eloquent-provider` 1.3 and `damienharper/auditor` 5.3. The audit tables only change
when [integrity](maintenance/integrity.md) is turned on (it is off by default): then run `audit:schema:update` (or
`migrate`). Republish the assets of the viewer (`php artisan vendor:publish --tag=auditor-assets --force`, or
`php artisan auditor:install`): `app.css` changed. With `mcp` on, `damienharper/auditor-mcp` must be 1.1 or later.

- **Integrity**: `integrity` turns on the hash chain, the signed checkpoints and the scheduled seals and verifications
  (see [Integrity](maintenance/integrity.md)); each verification is stored, unless `integrity.verify.record` is false
  (a host with the verify keys only, or a read-only database user).
- **Viewer**: with integrity on, the overview lists the chained tables, the model stream shows a panel (section
  `dh_auditor_integrity`) and the actions covered by the last seal are marked (see [Integrity](viewer/index.md#-integrity)).
  A view that overrides `audit/audits.blade.php` gets `integrity` (by audit table), `audit/entity.blade.php` gets
  `integrity` (null when the model is not chained), and `history/row.blade.php` gets `row['sealed']` (the date of the
  seal, or null).
- **MCP**: the `get_integrity_status` tool (`mcp.integrity_status`).

## ⬆️ Upgrading to 1.1

1.1 needs `damienharper/auditor-eloquent-provider` 1.2 and no schema change. Republish the assets of the viewer
(`php artisan vendor:publish --tag=auditor-assets --force`, or `php artisan auditor:install`): `viewer.js` changed.

- **Model stream** (`/audit/{entity}`): **Show older actions** loads the next actions below the list through a cursor
  (`?after=`), instead of numbered pages (`?page=`, now ignored): a page costs the same at any depth. The header count
  and the filter lists are cached with the activity graph (see the
  [viewer](viewer/index.md#model-stream-auditentity)). A view that overrides `audit/entity.blade.php` gets
  `actionCount`, `more`, `moreRoute`, `moreRouteParameters`, `detailsRoute` and `detailsRouteParameters`; `paginator`
  is still passed, with a single page.
- **Lists of actions**: the technical details of an action are loaded by `viewer.js` when they are opened (a view that
  overrides `history/row.blade.php` gets `detailsUrl`, and renders `history/details.blade.php` inline when it is null).
  They are fetched from the same origin: a Content-Security-Policy must allow it (`connect-src` or `default-src` with
  `'self'`). Without JavaScript, the toggle leads to the page of the action.
- **`batch_size`** now defaults to `'auto'` (`AUDITOR_BATCH_SIZE`, empty included): the audit entries of a transaction
  are written with multi-row `INSERT`s, by 500, unless a listener of the auditor's Symfony dispatcher runs after its
  subscriber or another storage provider stores them. `Event::listen()` listeners do not stop it. Set
  `AUDITOR_BATCH_SIZE=0` for the previous behaviour (see [batch_size](configuration/index.md#batch_size)).
