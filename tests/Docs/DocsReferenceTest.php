<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Docs;

use DH\AuditorLaravel\Tests\TestCase;
use PHPUnit\Framework\Attributes\Small;

/**
 * @internal
 */
#[Small]
final class DocsReferenceTest extends TestCase
{
    private const string CONFIGURATION_PAGE = __DIR__.'/../../docs/configuration/index.md';

    public function testGeneratedBlocksAreUpToDate(): void
    {
        $outdated = Reference::create()->outdated(\dirname(__DIR__, 2).'/docs', false);

        $this->assertSame([], $outdated, 'Run "composer docs:reference" and commit the changes.');
    }

    public function testEveryOptionHasASection(): void
    {
        /** @var array<string, mixed> $config */
        $config = require \dirname(__DIR__, 2).'/config/auditor.php';

        /** @var array<string, mixed> $viewer */
        $viewer = $config['viewer'];
        // the viewer options have a section each, the "viewer" group none
        $options = [...array_diff(array_keys($config), ['viewer']), ...\array_map(static fn (string $key): string => 'viewer.'.$key, array_keys($viewer))];

        // headings of the page, not of its code samples
        $page = (string) preg_replace('/^(```|~~~).*?^\1$/ms', '', (string) file_get_contents(self::CONFIGURATION_PAGE));
        preg_match_all('/^#{2,3} (?:[^\x00-\x7F]\S* )?(.+)$/m', $page, $matches);
        $documented = array_merge(...\array_map(static fn (string $heading): array => explode(' / ', $heading), $matches[1]));

        $this->assertSame([], array_values(array_diff($options, $documented)), 'Options of config/auditor.php without a section in docs/configuration/index.md.');
    }

    public function testCommentsAreLeftOut(): void
    {
        $file = tempnam(sys_get_temp_dir(), 'config');
        file_put_contents($file, "<?php\n\ndeclare(strict_types=1);\n\nreturn [\n    /*\n    | Comment\n    */\n    'a' => 1, // trailing\n\n\n    'b' => [\n        'c' => 2,\n    ],\n    'd' => 'x\n\ny',\n];\n");

        try {
            $this->assertSame("```php\n// config/auditor.php\nreturn [\n    'a' => 1,\n    'b' => [\n        'c' => 2,\n    ],\n    'd' => 'x\n\ny',\n];\n```", ConfigReference::render($file));
        } finally {
            unlink($file);
        }
    }

    public function testABlockWithoutClosingLineIsRefused(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind);

        $this->expectException(\UnexpectedValueException::class);
        $reference->update("<!-- reference:thing A -->\nkept\n<!-- reference:thing B -->\nold\n<!-- /reference -->\n");
    }

    public function testAClosingLineWithoutBlockIsRefused(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind);

        $this->expectException(\UnexpectedValueException::class);
        $reference->update("<!-- reference: thing A -->\nold\n<!-- /reference -->\n");
    }

    public function testCodeSamplesAreLeftAlone(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind);
        $markdown = "````md\n```\n<!-- reference:thing A -->\nkept\n```\n<!-- /reference -->\n````\n";

        $this->assertSame($markdown, $reference->update($markdown));
    }

    public function testWindowsLineEndingsAreRewritten(): void
    {
        $reference = new MarkdownReference(static fn (string $kind, string $argument): string => $kind.' of '.$argument);

        $this->assertSame(
            "Intro\n<!-- reference:thing A -->\nthing of A\n<!-- /reference -->\n",
            $reference->update("Intro\r\n<!-- reference:thing A -->\r\nold\r\n<!-- /reference -->\r\n"),
        );
    }
}
