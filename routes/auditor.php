<?php

declare(strict_types=1);

use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Http\Controllers\ViewerController;
use DH\AuditorLaravel\Http\Middleware\AuthorizeViewer;
use Illuminate\Support\Facades\Route;

$config = AuditorServiceProvider::viewerOptions(config('auditor.viewer'));

Route::middleware([...$config['middleware'], AuthorizeViewer::class])
    ->prefix($config['prefix'])
    ->name('auditor.')
    ->group(static function (): void {
        Route::get('/', [ViewerController::class, 'index'])->name('index');
        Route::get('/transaction/{hash}', [ViewerController::class, 'transaction'])->name('transaction');
        Route::get('/user/{id}', [ViewerController::class, 'user'])->name('user')->where('id', '.{1,255}');
        // an object id may hold slashes (string keys), which the URL generator does not encode: the pages of an
        // object come before its history, whose id takes the rest of the path
        Route::get('/{entity}/{id}/revisions', [ViewerController::class, 'revisions'])->name('revisions')->where('id', '.+');
        Route::get('/{entity}/{id}/compare', [ViewerController::class, 'compare'])->name('compare')->where('id', '.+');
        Route::get('/{entity}/{id?}', [ViewerController::class, 'entity'])->name('entity')->where('id', '.+');
    });
