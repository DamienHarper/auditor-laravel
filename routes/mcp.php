<?php

declare(strict_types=1);

use DH\AuditorLaravel\AuditorServiceProvider;
use DH\AuditorLaravel\Http\Controllers\McpController;
use DH\AuditorLaravel\Http\Middleware\EnsureAuditorIsEnabled;
use Illuminate\Support\Facades\Route;

// The endpoint of the MCP server, at "mcp" under the prefix of the viewer, whether the viewer is enabled or not; it
// has its own middleware (a token guard, no session) and checks the ability of the client itself
Route::middleware([EnsureAuditorIsEnabled::class, ...AuditorServiceProvider::mcpOptions(config('auditor.mcp'))['http']['middleware']])
    ->prefix(AuditorServiceProvider::viewerOptions(config('auditor.viewer'))['prefix'])
    ->name('auditor.')
    ->group(static function (): void {
        Route::match(['GET', 'POST', 'DELETE'], '/mcp', McpController::class)->name('mcp');
    });
