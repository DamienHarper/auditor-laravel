<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Fixtures\Agents;

use DH\AuditorLaravel\Tests\Fixtures\Post;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;

final class RenamePost implements Tool
{
    public function description(): string
    {
        return 'Renames the post.';
    }

    public function handle(Request $request): string
    {
        $title = $request->string('title')->toString();
        Post::query()->firstOrFail()->update(['title' => $title]);
        if ('fail' === $title) {
            throw new \RuntimeException('The tool failed.');
        }

        return 'Renamed.';
    }

    public function schema(JsonSchema $schema): array
    {
        return ['title' => $schema->string()->required()];
    }
}
