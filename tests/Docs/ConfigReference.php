<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Tests\Docs;

/**
 * The published configuration file without its comments: the options and their defaults at a glance.
 */
final class ConfigReference
{
    public static function render(string $file): string
    {
        // whitespace tokens merged once the comments are gone, then kept on one line break: the comments separated
        // the options; strings keep their blank lines
        $tokens = [];
        foreach (\PhpToken::tokenize((string) file_get_contents($file)) as $token) {
            if ($token->is([T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG])) {
                continue;
            }

            $last = array_key_last($tokens);
            if (null !== $last && $token->is(T_WHITESPACE) && $tokens[$last]->is(T_WHITESPACE)) {
                $tokens[$last] = new \PhpToken(T_WHITESPACE, $tokens[$last]->text.$token->text);
            } else {
                $tokens[] = $token;
            }
        }

        $code = '';
        foreach ($tokens as $token) {
            $code .= $token->is(T_WHITESPACE) && str_contains($token->text, "\n")
                ? "\n".mb_substr($token->text, (int) mb_strrpos($token->text, "\n") + 1)
                : $token->text;
        }

        $code = (string) preg_replace('/^declare\(strict_types=1\);\s*/', '', mb_ltrim($code));

        return "```php\n// config/auditor.php\n".mb_trim($code)."\n```";
    }
}
