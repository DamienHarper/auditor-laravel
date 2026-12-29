<?php

declare(strict_types=1);

namespace DH\AuditorLaravel\Discovery;

use DH\Auditor\Attribute\Auditable;
use DH\AuditorLaravel\Tests\Discovery\ModelDiscoveryTest;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\Finder\Finder;

/**
 * Finds the Eloquent models that declare #[Auditable] in the given directories, as Doctrine finds the auditable
 * entities in its mapping: the provider only audits the models it is given.
 *
 * @see ModelDiscoveryTest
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
        // Only the files that name the attribute are parsed, and their classes autoloaded
        return $this->scan($paths, 'Auditable', $this->isAuditableModel(...))[0];
    }

    /**
     * Every model of the given directories, audited or not: for the diagnostic, as every class that extends another
     * one is autoloaded.
     *
     * @param iterable<mixed> $paths
     *
     * @return list<class-string<Model>> sorted class names
     */
    public function models(iterable $paths): array
    {
        return $this->scan($paths, 'extends', $this->isModel(...))[0];
    }

    /**
     * The files that name the attribute and whose class cannot be loaded: discover() skips them.
     *
     * @param iterable<mixed> $paths
     *
     * @return array<string, string> error by class name
     */
    public function failures(iterable $paths): array
    {
        return $this->scan($paths, 'Auditable', $this->isAuditableModel(...))[1];
    }

    /**
     * @param iterable<mixed>        $paths
     * @param string                 $needle  what the code of a file must contain to be parsed
     * @param \Closure(string): bool $accepts
     *
     * @return array{list<class-string<Model>>, array<string, string>} the models, and the errors by class name
     */
    private function scan(iterable $paths, string $needle, \Closure $accepts): array
    {
        $directories = [];
        foreach ($paths as $path) {
            if (\is_string($path) && is_dir($path)) {
                $directories[] = $path;
            }
        }

        if ([] === $directories) {
            return [[], []];
        }

        $models = [];
        $failures = [];
        foreach (new Finder()->files()->in($directories)->name('*.php') as $file) {
            $code = file_get_contents($file->getRealPath());
            if (false === $code || !str_contains($code, $needle)) {
                continue;
            }

            foreach ($this->classesOf($code) as $class) {
                // The class is autoloaded (its path must follow the autoload mapping): a file that fails to load, such
                // as a model whose parent class is a dev dependency, is skipped rather than breaking every request
                try {
                    if (!class_exists($class)) {
                        $failures[$class] = 'the class is not found by the autoloader (does its path follow its namespace?)';
                    } elseif ($accepts($class)) {
                        /** @var class-string<Model> $class */
                        $models[] = $class;
                    }
                } catch (\Throwable $throwable) {
                    $failures[$class] = $throwable->getMessage();
                }
            }
        }

        $models = array_values(array_unique($models));
        sort($models);
        ksort($failures);

        return [$models, $failures];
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
     * @param class-string $class
     */
    private function isModel(string $class): bool
    {
        return is_subclass_of($class, Model::class) && !new \ReflectionClass($class)->isAbstract();
    }

    /**
     * @param class-string $class
     */
    private function isAuditableModel(string $class): bool
    {
        return $this->isModel($class) && [] !== new \ReflectionClass($class)->getAttributes(Auditable::class, \ReflectionAttribute::IS_INSTANCEOF);
    }
}
