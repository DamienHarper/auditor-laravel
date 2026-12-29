<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Debugbar;

use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Article;
use DH\AuditorLaravel\Tests\Fixtures\Diagnostic\Remark;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Schema;

trait DiagnosticSchemaTrait
{
    /**
     * @param Application $app
     */
    #[\Override]
    protected function getEnvironmentSetUp($app): void
    {
        parent::getEnvironmentSetUp($app);
        $app['config']->set('auditor.discover', []);
        $app['config']->set('auditor.entities', [Article::class => [], Remark::class => []]);
    }

    private function createTables(): void
    {
        Schema::create('articles', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->integer('views')->default(0);
            $table->json('options')->nullable();
            $table->timestamps();
            $table->softDeletes();
        });
        Schema::create('tags', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        Schema::create('remarks', static function (Blueprint $table): void {
            $table->id();
            $table->foreignId('article_id');
            $table->string('body');
            $table->timestamps();
        });
        foreach (['article_tag', 'article_plain_tag'] as $name) {
            Schema::create($name, static function (Blueprint $table): void {
                $table->foreignId('article_id');
                $table->foreignId('tag_id');
                $table->integer('position')->default(0);
            });
        }

        $this->artisan('audit:schema:update')->assertExitCode(0);
    }
}
