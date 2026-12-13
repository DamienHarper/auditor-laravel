---
description: "Upgrade notes of auditor-laravel between minor versions: dependencies, behaviour changes of the viewer and of the configuration."
---

# Upgrading

> **What changes between minor versions of auditor-laravel**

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
