<?php

declare(strict_types=1);

use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Http\Controllers\ExportController;
use DH\AuditorLaravel\Http\Controllers\RevertController;
use DH\AuditorLaravel\Http\Controllers\ViewerController;
use DH\AuditorLaravel\Http\Middleware\AuthorizeViewer;
use DH\AuditorLaravel\Http\Middleware\EnsureAuditorIsEnabled;
use DH\AuditorLaravel\Http\Middleware\LogViewerAccess;
use Illuminate\Support\Facades\Route;

$config = AuditorServiceProvider::viewerOptions(config('auditor.viewer'));

// the access log comes first, so that the requests the other middleware refuse are logged with their status
Route::middleware([
    ...($config['access_log']['enabled'] ? [LogViewerAccess::class] : []),
    EnsureAuditorIsEnabled::class,
    ...$config['middleware'],
    AuthorizeViewer::class,
])
    ->domain($config['domain'])
    ->prefix($config['prefix'])
    ->name('auditor.')
    ->group(static function () use ($config): void {
        Route::get('/', [ViewerController::class, 'index'])->name('index');
        // before the pages of a model, whose name would take "export"
        Route::get('/export', ExportController::class)->name('export');
        Route::get('/transaction/{hash}', [ViewerController::class, 'transaction'])->name('transaction');
        if (null !== $config['revert_ability']) {
            Route::match(['GET', 'POST'], '/transaction/{hash}/revert', RevertController::class)->name('revert');
        }

        Route::get('/user/{id}', [ViewerController::class, 'user'])->name('user')->where('id', '.{1,255}');
        // an object id may hold slashes (string keys), which the URL generator does not encode: the pages of an
        // object come before its history, whose id takes the rest of the path
        Route::get('/{entity}/{id}/revisions', [ViewerController::class, 'revisions'])->name('revisions')->where('id', '.+');
        Route::get('/{entity}/{id}/compare', [ViewerController::class, 'compare'])->name('compare')->where('id', '.+');
        Route::get('/{entity}/{id?}', [ViewerController::class, 'entity'])->name('entity')->where('id', '.+');
    });
