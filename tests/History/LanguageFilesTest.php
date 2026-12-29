<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\History;

use DH\Auditor\Revert\ConflictStrategy;
use DH\Auditor\Revert\ObstacleKind;
use DH\Auditor\Revert\OperationKind;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Small;
use PHPUnit\Framework\TestCase;

/**
 * The language files of the package: every locale has the keys of the English files, the phrases are valid ICU
 * messages and every message keeps the parameters of its English version.
 *
 * @internal
 */
#[Small]
final class LanguageFilesTest extends TestCase
{
    private const array PARAMETERS = ['count' => 3, 'entity' => 'E', 'field' => 'F', 'label' => 'L', 'old' => 'O', 'new' => 'N', 'names' => 'a', 'id' => '7'];

    #[DataProvider('provideLocaleCases')]
    public function testEveryLocaleTranslatesEveryPhrase(string $locale): void
    {
        $reference = $this->messages('en', 'history');
        $messages = $this->messages($locale, 'history');

        $this->assertSame(array_keys($reference), array_keys($messages), 'Same keys, in the same order, as the English file.');

        foreach ($messages as $key => $message) {
            $formatter = \MessageFormatter::create($locale, $message);
            $this->assertNotNull($formatter, \sprintf('"%s" is a valid ICU message.', $key));
            $this->assertNotFalse($formatter->format(self::PARAMETERS), \sprintf('"%s" formats.', $key));

            preg_match_all('/\{(\w+)[},]/', $reference[$key], $expected);
            preg_match_all('/\{(\w+)[},]/', $message, $actual);
            $this->assertSame(array_unique($expected[1]), array_values(array_intersect(array_unique($expected[1]), $actual[1])), \sprintf('"%s" keeps the parameters of the English message.', $key));
        }
    }

    #[DataProvider('provideLocaleCases')]
    public function testEveryLocaleTranslatesTheViewer(string $locale): void
    {
        $reference = $this->messages('en', 'viewer');
        $messages = $this->messages($locale, 'viewer');

        $this->assertSame(array_keys($reference), array_keys($messages), 'Same keys, in the same order, as the English file.');

        foreach ($messages as $key => $message) {
            $this->assertStringNotContainsString('%', preg_replace('/\d+ ?%/', '', $message) ?? '', \sprintf('"%s" uses the :parameter placeholders of Laravel.', $key));

            preg_match_all('/:([a-z_]+)/', $reference[$key], $expected);
            preg_match_all('/:([a-z_]+)/', $message, $actual);
            $this->assertSame(array_values(array_unique($expected[1])), array_values(array_intersect(array_unique($expected[1]), $actual[1])), \sprintf('"%s" keeps the parameters of the English message.', $key));
            // a choice of trans_choice() names its ranges in every part, or in none
            $this->assertSame(str_contains($reference[$key], '|'), str_contains($message, '|'), \sprintf('"%s" is a choice in every locale, or in none.', $key));
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideLocaleCases(): iterable
    {
        foreach (['de', 'en', 'es', 'et', 'fr', 'it', 'nl', 'ru', 'uk'] as $locale) {
            yield $locale => [$locale];
        }
    }

    /**
     * The keys built from a value: Laravel shows the key itself when it has no text.
     */
    public function testTheCasesOfARevertHaveAText(): void
    {
        $messages = $this->messages('en', 'viewer');

        foreach (['obstacle' => ObstacleKind::cases(), 'operation' => OperationKind::cases(), 'strategy' => ConflictStrategy::cases()] as $group => $cases) {
            foreach ($cases as $case) {
                $this->assertArrayHasKey('audit.revert.'.$group.'.'.$case->value, $messages);
            }
        }
    }

    /**
     * @return array<string, string>
     */
    private function messages(string $locale, string $file): array
    {
        $messages = require \dirname(__DIR__, 2).'/lang/'.$locale.'/'.$file.'.php';
        $this->assertIsArray($messages);

        return self::flatten($messages);
    }

    /**
     * @param array<array-key, mixed> $messages
     *
     * @return array<string, string>
     */
    private static function flatten(array $messages, string $prefix = ''): array
    {
        $flat = [];
        foreach ($messages as $key => $message) {
            if (\is_array($message)) {
                $flat += self::flatten($message, $prefix.$key.'.');
            } else {
                self::assertIsString($message);
                $flat[$prefix.$key] = $message;
            }
        }

        return $flat;
    }
}
