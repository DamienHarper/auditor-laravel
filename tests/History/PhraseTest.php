<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\History;

use DH\AuditorLaravel\History\Fragment;
use DH\AuditorLaravel\History\Phrase;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
#[Small]
final class PhraseTest extends TestCase
{
    public function testSlicesOfAPhrase(): void
    {
        $phrase = new Phrase([Fragment::of(['a']), Fragment::of(['b']), Fragment::of(['c']), Fragment::of(['d'])], null, ', ', ' and ');

        $this->assertSame('a, b, c and d', (string) $phrase);
        $this->assertSame('a, b', $this->text($phrase->getPartsOf(0, 2)), 'Inside the phrase, the separator.');
        $this->assertSame(', c and d', $this->text($phrase->getPartsOf(2)), 'Each fragment keeps the separator before it.');
        $this->assertSame(' and d', $this->text($phrase->getPartsOf(3)));
        $this->assertSame('', $this->text($phrase->getPartsOf(4)));
        $this->assertSame($this->text($phrase->getParts()), $this->text($phrase->getPartsOf(0)));
        $this->assertCount(\count($phrase->getParts()), $phrase->getPartsOf(0));
    }

    public function testTheNoteIsSaidAfterTheText(): void
    {
        $this->assertSame('a (note)', (string) new Phrase([Fragment::of(['a'])], note: '(note)'));
        $this->assertSame('a', (string) new Phrase([Fragment::of(['a'])]));
        $this->assertSame('', (string) new Phrase([], note: '(note)'), 'A note alone tells nothing.');
        $this->assertSame('a', $this->text(new Phrase([Fragment::of(['a'])], note: '(note)')->getParts()));
    }

    /**
     * @param list<\Stringable> $parts
     */
    private function text(array $parts): string
    {
        return implode('', \array_map(\strval(...), $parts));
    }
}
