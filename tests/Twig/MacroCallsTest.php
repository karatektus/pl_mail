<?php

declare(strict_types=1);

namespace App\Tests\Twig;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Twig\Environment;
use Twig\Node\Expression\MacroReferenceExpression;
use Twig\Node\ImportNode;
use Twig\Node\MacroNode;
use Twig\Node\ModuleNode;
use Twig\Node\Node;

/**
 * Every macro call passes what the macro asks for, and nothing it does not take.
 *
 * Twig 3.29 deprecates both and Twig 4 throws. It finds out while rendering, so
 * a call in a branch no test reaches is only heard of from somebody's log: the
 * list toolbar wrote dozens of lines there for every page (#1241). This reads
 * the parsed templates instead, which covers every call there is.
 */
final class MacroCallsTest extends KernelTestCase
{
    public function testEveryCallMatchesTheMacroItNames(): void
    {
        $modules = $this->modules();
        $macros  = [];

        foreach ($modules as $template => $module) {
            foreach ($this->nodes($module, MacroNode::class) as $macro) {
                $macros[$template][$macro->getAttribute('name')] = $macro;
            }
        }

        $checked  = 0;
        $problems = [];

        foreach ($modules as $template => $module) {
            $imports = $this->nodes($module, ImportNode::class);

            foreach ($this->nodes($module, MacroReferenceExpression::class) as $call) {
                $name  = $call->getAttribute('name');
                $where = sprintf('%s:%d %s()', $template, $call->getTemplateLine(), $name);
                $macro = $macros[$this->source($call, $imports, $template)][$name] ?? null;

                if (null === $macro) {
                    $problems[] = $where.' names a macro this test cannot find';

                    continue;
                }

                ++$checked;

                foreach ($this->mismatches($call, $macro) as $mismatch) {
                    $problems[] = $where.' '.$mismatch;
                }
            }
        }

        self::assertGreaterThan(0, $checked);
        self::assertSame([], $problems);
    }

    /** @return array<string, ModuleNode> */
    private function modules(): array
    {
        $twig    = self::getContainer()->get(Environment::class);
        $root    = self::getContainer()->getParameter('kernel.project_dir').'/templates/';
        $modules = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $file) {
            if ('twig' !== $file->getExtension()) {
                continue;
            }

            $template           = substr($file->getPathname(), strlen($root));
            $modules[$template] = $twig->parse($twig->tokenize($twig->getLoader()->getSourceContext($template)));
        }

        return $modules;
    }

    /**
     * @template T of Node
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function nodes(Node $node, string $class): array
    {
        $found = $node instanceof $class ? [$node] : [];

        foreach ($node as $child) {
            $found = [...$found, ...$this->nodes($child, $class)];
        }

        // An embed's body is a module of its own, kept beside the tree.
        if (true === $node->hasAttribute('embedded_templates')) {
            foreach ($node->getAttribute('embedded_templates') as $embedded) {
                $found = [...$found, ...$this->nodes($embedded, $class)];
            }
        }

        return $found;
    }

    /**
     * The template whose macro a call names. `from` ties the call to its import
     * by the variable node itself, `import … as` by the variable's name.
     *
     * @param list<ImportNode> $imports
     */
    private function source(MacroReferenceExpression $call, array $imports, string $template): string
    {
        $variable = $call->getNode('template');
        $alias    = $variable->getAttribute('name');

        foreach ($imports as $import) {
            $imported = $import->getNode('var')->getNode('var');

            if ($variable !== $imported && (null === $alias || $alias !== $imported->getAttribute('name'))) {
                continue;
            }

            $from = $import->getNode('expr');

            return true === $from->hasAttribute('value') ? $from->getAttribute('value') : $template;
        }

        return $template;
    }

    /** @return list<string> */
    private function mismatches(MacroReferenceExpression $call, MacroNode $macro): array
    {
        $required = [];

        foreach ($this->pairs($macro->getNode('arguments')) as [$name, $default]) {
            $required[$name] = $default->hasAttribute('is_implicit');
        }

        $names    = array_keys($required);
        $variadic = null !== $macro->getAttribute('variadic_name');
        $problems = [];

        foreach ($this->pairs($call->getNode('arguments')) as [$key]) {
            $name = is_int($key) ? $names[$key] ?? null : $key;

            if (null !== $name && true === array_key_exists($name, $required)) {
                $required[$name] = false;
            } elseif (false === $variadic) {
                $problems[] = sprintf('passes "%s", which the macro does not take', $key);
            }
        }

        foreach (array_keys(array_filter($required)) as $name) {
            $problems[] = sprintf('leaves out "%s", which has no default', $name);
        }

        return $problems;
    }

    /** @return list<array{int|string, Node}> */
    private function pairs(Node $arguments): array
    {
        return array_map(
            static fn (array $pair): array => [
                $pair[0]->getAttribute(true === $pair[0]->hasAttribute('value') ? 'value' : 'name'),
                $pair[1],
            ],
            array_chunk(iterator_to_array($arguments, false), 2),
        );
    }
}
