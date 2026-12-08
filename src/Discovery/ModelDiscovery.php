<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Discovery;

use DH\Auditor\Attribute\Auditable;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\Finder\Finder;

/**
 * Finds the Eloquent models that declare #[Auditable] in the given directories, as Doctrine finds the auditable
 * entities in its mapping: the provider only audits the models it is given.
 */
final class ModelDiscovery
{
    /**
     * @param iterable<mixed> $paths directories to scan (missing ones are skipped)
     *
     * @return list<class-string<Model>> sorted class names
     */
    public function discover(iterable $paths): array
    {
        $directories = [];
        foreach ($paths as $path) {
            if (\is_string($path) && is_dir($path)) {
                $directories[] = $path;
            }
        }

        if ([] === $directories) {
            return [];
        }

        $models = [];
        foreach (new Finder()->files()->in($directories)->name('*.php') as $file) {
            $class = $this->classFromFile($file->getRealPath());
            if (null !== $class && $this->isAuditableModel($class)) {
                $models[] = $class;
            }
        }

        $models = array_values(array_unique($models));
        sort($models);

        return $models;
    }

    /**
     * The first class declared in a file, read from its tokens: the file is not loaded and its path needs not follow
     * the namespace.
     */
    private function classFromFile(string $path): ?string
    {
        $code = file_get_contents($path);
        if (false === $code) {
            return null;
        }

        $tokens = \PhpToken::tokenize($code);
        $namespace = '';
        $count = \count($tokens);

        for ($i = 0; $i < $count; ++$i) {
            if ($tokens[$i]->is(T_NAMESPACE)) {
                $namespace = '';
                for (++$i; $i < $count && !$tokens[$i]->is([';', '{']); ++$i) {
                    if ($tokens[$i]->is([T_NAME_QUALIFIED, T_STRING])) {
                        $namespace .= $tokens[$i]->text;
                    }
                }

                continue;
            }

            if (!$tokens[$i]->is(T_CLASS)) {
                continue;
            }

            // The name follows the keyword: "Foo::class" and "new class" are followed by something else
            for (++$i; $i < $count; ++$i) {
                if ($tokens[$i]->is(T_STRING)) {
                    return mb_ltrim($namespace.'\\'.$tokens[$i]->text, '\\');
                }

                if (!$tokens[$i]->isIgnorable()) {
                    break;
                }
            }
        }

        return null;
    }

    /**
     * @phpstan-assert-if-true class-string<Model> $class
     */
    private function isAuditableModel(string $class): bool
    {
        if (!class_exists($class)) {
            return false;
        }

        $reflection = new \ReflectionClass($class);

        return !$reflection->isAbstract()
            && $reflection->isSubclassOf(Model::class)
            && [] !== $reflection->getAttributes(Auditable::class, \ReflectionAttribute::IS_INSTANCEOF);
    }
}
