<?php

declare(strict_types=1);

use DH\AuditorLaravel\Http\Controllers\AuditController;
use Illuminate\Support\Facades\Route;

/** @var array{middleware: list<string>, prefix: string} $config */
$config = config('auditor.viewer');

Route::middleware($config['middleware'])
    ->prefix($config['prefix'])
    ->name('auditor.')
    ->group(static function (): void {
        Route::get('/', [AuditController::class, 'index'])->name('index');
        Route::get('/{entity}', [AuditController::class, 'show'])->name('show');
    });
