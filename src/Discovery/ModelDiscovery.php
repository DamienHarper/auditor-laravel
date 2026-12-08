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
            $code = file_get_contents($file->getRealPath());

            // Only the files that name the attribute are parsed, and their classes autoloaded
            if (false === $code || !str_contains($code, 'Auditable')) {
                continue;
            }

            foreach ($this->classesOf($code) as $class) {
                if ($this->isAuditableModel($class)) {
                    $models[] = $class;
                }
            }
        }

        $models = array_values(array_unique($models));
        sort($models);

        return $models;
    }

    /**
     * The classes declared in a file, read from its tokens.
     *
     * @return list<string>
     */
    private function classesOf(string $code): array
    {
        $tokens = \PhpToken::tokenize($code);
        $namespace = '';
        $classes = [];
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
                    $classes[] = mb_ltrim($namespace.'\\'.$tokens[$i]->text, '\\');

                    break;
                }

                if (!$tokens[$i]->isIgnorable()) {
                    break;
                }
            }
        }

        return $classes;
    }

    /**
     * @phpstan-assert-if-true class-string<Model> $class
     */
    private function isAuditableModel(string $class): bool
    {
        // The class is autoloaded (its path must follow the autoload mapping): a file that fails to load, such as a
        // model whose parent class is a dev dependency, is skipped rather than breaking every request
        try {
            if (!class_exists($class)) {
                return false;
            }

            $reflection = new \ReflectionClass($class);
        } catch (\Throwable) {
            return false;
        }

        return !$reflection->isAbstract()
            && $reflection->isSubclassOf(Model::class)
            && [] !== $reflection->getAttributes(Auditable::class, \ReflectionAttribute::IS_INSTANCEOF);
    }
}
