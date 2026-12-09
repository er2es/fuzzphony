<?php

declare(strict_types=1);

namespace Fuzzphony\Tools;

use Fuzzphony\Bundle\FuzzphonyBundle;
use Symfony\Component\Config\Definition\ArrayNode;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\Config\Definition\Loader\DefinitionFileLoader;
use Symfony\Component\Config\Definition\NodeInterface;
use Symfony\Component\Config\Definition\PrototypedArrayNode;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;

/**
 * Backward-compatibility check of the public API against a committed baseline (tests/bc-baseline.json).
 *
 * snapshot() reflects the explicit public list (tests/Unit/PublicApiTest::PUBLIC): per class its kind, stability, constants,
 * enum cases, public properties and public methods (parameters with type, default and variadic, return type), plus the
 * bundle's configuration tree and the console commands (name, arguments, options). compare() diffs a baseline with a live
 * snapshot: removal or narrowing is a violation, an addition is allowed. A violation in experimental code (tagged
 * `@experimental`, the `linkage` configuration subtree, the `fuzzphony:linkage:*` commands) is only a warning. A violation
 * is waived by its id in bc-allowed.json (with a reason and the CHANGELOG entry that announces it).
 *
 * Usage: `php tools/bc-check.php [--write]` (see CONTRIBUTING.md).
 *
 * @internal
 */
final class BcCheck
{
    /**
     * @param list<class-string> $classes
     * @param class-string<FuzzphonyBundle> $bundleClass
     * @param list<class-string<Command>> $commands
     *
     * @return array{classes: array<string, array<string, mixed>>, config: array<string, string>, defaults: array<string, string>, commands: array<string, array<string, mixed>>}
     */
    public static function snapshot(array $classes, array $commands, string $bundleClass): array
    {
        $out = ['classes' => [], 'config' => self::config($bundleClass), 'defaults' => self::defaults($bundleClass), 'commands' => []];
        foreach ($classes as $class) {
            $out['classes'][$class] = self::describeClass(new \ReflectionClass($class));
        }
        foreach ($commands as $command) {
            $out['commands'] += self::describeCommand($command);
        }
        ksort($out['classes']);
        ksort($out['config']);
        ksort($out['defaults']);
        ksort($out['commands']);

        return $out;
    }

    /**
     * @param array<mixed, mixed> $baseline
     * @param array<mixed, mixed> $live
     *
     * @return list<array{id: string, experimental: bool}> every violation (callers apply the waivers and the experimental rule)
     */
    public static function compare(array $baseline, array $live): array
    {
        $v = [];
        $add = static function (string $id, bool $experimental) use (&$v): void {
            $v[] = ['id' => $id, 'experimental' => $experimental];
        };

        foreach (self::arr($baseline['classes'] ?? []) as $class => $old) {
            $old = self::arr($old);
            $exp = ($old['stability'] ?? '') === 'experimental';
            $new = self::arr(self::arr($live['classes'] ?? [])[$class] ?? null);
            if ($new === []) {
                $add($class . ' removed', $exp);
                continue;
            }
            if (($old['kind'] ?? null) !== ($new['kind'] ?? null)) {
                $add($class . ' kind changed', $exp);
            }
            foreach (self::arr($old['constants'] ?? []) as $name => $value) {
                $cur = self::arr($new['constants'] ?? []);
                if (!array_key_exists($name, $cur)) {
                    $add($class . '::' . $name . ' constant removed', $exp);
                } elseif ($cur[$name] !== $value) {
                    $add($class . '::' . $name . ' constant value changed', $exp);
                }
            }
            foreach (self::arr($old['cases'] ?? []) as $case) {
                if (!in_array($case, self::arr($new['cases'] ?? []), true)) {
                    $add($class . '::' . self::str($case) . ' case removed', $exp);
                }
            }
            foreach (self::arr($old['properties'] ?? []) as $name => $prop) {
                $cur = self::arr(self::arr($new['properties'] ?? [])[$name] ?? null);
                if ($cur === []) {
                    $add($class . '::$' . $name . ' property removed', $exp);
                } elseif (!self::typeNarrows(self::str(self::arr($prop)['type'] ?? ''), self::str($cur['type'] ?? ''), false)) {
                    $add($class . '::$' . $name . ' property type narrowed', $exp);
                }
            }
            foreach (self::arr($old['methods'] ?? []) as $name => $method) {
                $cur = self::arr(self::arr($new['methods'] ?? [])[$name] ?? null);
                if ($cur === []) {
                    $add($class . '::' . $name . '() removed', $exp);
                    continue;
                }
                foreach (self::compareMethod(self::arr($method), $cur) as $problem) {
                    $add($class . '::' . $name . '() ' . $problem, $exp);
                }
            }
        }

        foreach (self::arr($baseline['config'] ?? []) as $path => $type) {
            $exp = $path === 'linkage' || str_starts_with($path, 'linkage.');
            $cur = self::arr($live['config'] ?? []);
            if (!array_key_exists($path, $cur)) {
                $add('config ' . $path . ' removed', $exp);
            } elseif ($cur[$path] !== $type) {
                $add('config ' . $path . ' type changed', $exp);
            }
        }

        // frozen defaults: a changed default changes what an install without the key gets (linkage only warns until 1.2.0)
        foreach (self::arr($baseline['defaults'] ?? []) as $path => $default) {
            $cur = self::arr($live['defaults'] ?? []);
            if (array_key_exists($path, $cur) && $cur[$path] !== $default) {
                $add('config ' . $path . ' default changed from ' . self::str($default) . ' to ' . self::str($cur[$path]), $path === 'linkage' || str_starts_with($path, 'linkage.'));
            }
        }

        foreach (self::arr($baseline['commands'] ?? []) as $name => $old) {
            $old = self::arr($old);
            $exp = str_starts_with($name, 'fuzzphony:linkage:');
            $new = self::arr(self::arr($live['commands'] ?? [])[$name] ?? null);
            if ($new === []) {
                $add('command ' . $name . ' removed', $exp);
                continue;
            }
            foreach (self::arr($old['arguments'] ?? []) as $arg => $def) {
                $cur = self::arr(self::arr($new['arguments'] ?? [])[$arg] ?? null);
                if ($cur === []) {
                    $add('command ' . $name . ' argument ' . $arg . ' removed', $exp);
                } elseif (self::b($cur['required'] ?? false) && !self::b(self::arr($def)['required'] ?? false)) {
                    $add('command ' . $name . ' argument ' . $arg . ' became required', $exp);
                } elseif (($cur['array'] ?? false) !== self::arr($def)['array']) {
                    $add('command ' . $name . ' argument ' . $arg . ' array mode changed', $exp);
                }
            }
            foreach (self::arr($new['arguments'] ?? []) as $arg => $def) {
                if (!array_key_exists($arg, self::arr($old['arguments'] ?? [])) && self::b(self::arr($def)['required'] ?? false)) {
                    $add('command ' . $name . ' new required argument ' . $arg, $exp);
                }
            }
            foreach (self::arr($old['options'] ?? []) as $opt => $def) {
                $cur = self::arr(self::arr($new['options'] ?? [])[$opt] ?? null);
                if ($cur === []) {
                    $add('command ' . $name . ' option --' . $opt . ' removed', $exp);
                } elseif ($cur['shortcut'] !== self::arr($def)['shortcut'] || $cur['acceptValue'] !== self::arr($def)['acceptValue'] || $cur['array'] !== self::arr($def)['array']) {
                    $add('command ' . $name . ' option --' . $opt . ' changed (shortcut, value mode or array)', $exp);
                } elseif (self::b($cur['valueRequired'] ?? false) && !self::b(self::arr($def)['valueRequired'] ?? false) && self::b(self::arr($def)['acceptValue'] ?? false)) {
                    $add('command ' . $name . ' option --' . $opt . ' value became required', $exp);
                }
            }
        }

        return $v;
    }

    /**
     * @param list<array{id: string, experimental: bool}> $violations
     * @param list<string> $allowed ids from bc-allowed.json
     *
     * @return array{errors: list<string>, warnings: list<string>, waived: list<string>, unused: list<string>}
     */
    public static function judge(array $violations, array $allowed): array
    {
        $r = ['errors' => [], 'warnings' => [], 'waived' => [], 'unused' => []];
        $seen = [];
        foreach ($violations as $violation) {
            if (in_array($violation['id'], $allowed, true)) {
                $r['waived'][] = $violation['id'];
                $seen[$violation['id']] = true;
            } elseif ($violation['experimental']) {
                $r['warnings'][] = $violation['id'];
            } else {
                $r['errors'][] = $violation['id'];
            }
        }
        foreach ($allowed as $id) {
            if (!isset($seen[$id])) {
                $r['unused'][] = $id;
            }
        }

        return $r;
    }

    /**
     * @param array<mixed, mixed> $old
     * @param array<mixed, mixed> $new
     *
     * @return list<string>
     */
    private static function compareMethod(array $old, array $new): array
    {
        $p = [];
        if (($old['static'] ?? false) !== ($new['static'] ?? false)) {
            $p[] = 'static changed';
        }
        $oldParams = array_values(self::arr($old['params'] ?? []));
        $newParams = array_values(self::arr($new['params'] ?? []));
        foreach ($oldParams as $i => $o) {
            $o = self::arr($o);
            $n = self::arr($newParams[$i] ?? null);
            if ($n === []) {
                if (!self::b($o['variadic'] ?? false) || $newParams === []) {
                    $p[] = 'parameter $' . self::str($o['name'] ?? '') . ' removed';
                }
                continue;
            }
            if ($n['name'] !== $o['name']) {
                $p[] = 'parameter $' . self::str($o['name'] ?? '') . ' renamed';
            }
            if (!self::typeNarrows(self::str($o['type'] ?? ''), self::str($n['type'] ?? ''), true)) {
                $p[] = 'parameter $' . self::str($o['name'] ?? '') . ' type narrowed';
            }
            if (self::b($o['optional'] ?? false) && !self::b($n['optional'] ?? false)) {
                $p[] = 'parameter $' . self::str($o['name'] ?? '') . ' became required';
            }
            if (($o['variadic'] ?? false) !== ($n['variadic'] ?? false)) {
                $p[] = 'parameter $' . self::str($o['name'] ?? '') . ' variadic changed';
            }
            if (($o['byRef'] ?? false) !== ($n['byRef'] ?? false)) {
                $p[] = 'parameter $' . self::str($o['name'] ?? '') . ' by-reference changed';
            }
        }
        foreach (array_slice($newParams, count($oldParams)) as $n) {
            if (!self::b(self::arr($n)['optional'] ?? false)) {
                $p[] = 'new required parameter $' . self::str(self::arr($n)['name']);
            }
        }
        if (!self::typeNarrows(self::str($new['return'] ?? ''), self::str($old['return'] ?? ''), true)) {
            $p[] = 'return type widened or removed';
        }

        return $p;
    }

    /**
     * Whether `$new` accepts at least everything `$old` accepted. Parameters and properties use `$new` as the wider side
     * (the call site passes `$old`-typed values); a return type is checked with the arguments swapped. An empty type
     * (untyped) and `mixed` accept everything. `$strict` is unused today and kept for symmetry of the two callers.
     */
    private static function typeNarrows(string $old, string $new, bool $strict): bool
    {
        unset($strict);
        if ($new === '' || $new === 'mixed') {
            return true;
        }
        if ($old === '' || $old === 'mixed') {
            return false;
        }
        $newSet = self::members($new);
        foreach (self::members($old) as $member) {
            if (!in_array($member, $newSet, true)) {
                return false;
            }
        }

        return true;
    }

    /** @return list<string> */
    private static function members(string $type): array
    {
        $type = str_replace(['(', ')'], '', $type);
        $m = [];
        foreach (explode('|', $type) as $part) {
            if (str_starts_with($part, '?')) {
                $m[] = 'null';
                $part = substr($part, 1);
            }
            $m[] = $part;
        }

        return array_values(array_unique($m));
    }

    /**
     * @param \ReflectionClass<object> $r
     *
     * @return array<string, mixed>
     */
    private static function describeClass(\ReflectionClass $r): array
    {
        $doc = (string) $r->getDocComment();
        $d = [
            'kind' => $r->isEnum() ? 'enum' : ($r->isInterface() ? 'interface' : ($r->isTrait() ? 'trait' : ($r->isAbstract() ? 'abstract class' : ($r->isFinal() ? 'final class' : 'class')))),
            'stability' => str_contains($doc, '@experimental') ? 'experimental' : 'stable',
            'constants' => [],
            'cases' => [],
            'properties' => [],
            'methods' => [],
        ];
        foreach ($r->getReflectionConstants(\ReflectionClassConstant::IS_PUBLIC) as $c) {
            if (str_contains((string) $c->getDocComment(), '@internal')) {
                continue;
            }
            if ($c->isEnumCase()) {
                $d['cases'][] = $c->getName();
            } else {
                $value = $c->getValue();
                $d['constants'][$c->getName()] = is_int($value) || is_string($value) || is_bool($value) || $value === null ? $value : var_export($value, true);
            }
        }
        foreach ($r->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
            if (str_contains((string) $prop->getDocComment(), '@internal') || $prop->getDeclaringClass()->getName() !== $r->getName() && $prop->getDeclaringClass()->isInternal()) {
                continue;
            }
            $d['properties'][$prop->getName()] = ['type' => (string) $prop->getType()];
        }
        foreach ($r->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
            if (str_contains((string) $method->getDocComment(), '@internal') || $method->getDeclaringClass()->isInternal()) {
                continue;
            }
            $params = [];
            foreach ($method->getParameters() as $param) {
                $params[] = [
                    'name' => $param->getName(),
                    'type' => (string) $param->getType(),
                    'optional' => $param->isOptional(),
                    'variadic' => $param->isVariadic(),
                    'byRef' => $param->isPassedByReference(),
                ];
            }
            $d['methods'][$method->getName()] = [
                'static' => $method->isStatic(),
                'params' => $params,
                'return' => (string) $method->getReturnType(),
            ];
        }
        ksort($d['constants']);
        sort($d['cases']);
        ksort($d['properties']);
        ksort($d['methods']);

        return $d;
    }

    /**
     * @param class-string<Command> $class
     *
     * @return array<string, array<string, mixed>>
     */
    private static function describeCommand(string $class): array
    {
        $r = new \ReflectionClass($class);
        $attribute = $r->getAttributes(AsCommand::class)[0] ?? null;
        if ($attribute === null) {
            throw new \LogicException($class . ' has no #[AsCommand]');
        }
        $names = explode('|', (string) $attribute->newInstance()->name);
        $command = $r->newInstanceWithoutConstructor();
        (new \ReflectionMethod(Command::class, '__construct'))->invoke($command, $names[0]);
        $definition = $command->getDefinition();
        $arguments = [];
        foreach ($definition->getArguments() as $argument) {
            $arguments[$argument->getName()] = ['required' => $argument->isRequired(), 'array' => $argument->isArray()];
        }
        $options = [];
        foreach ($definition->getOptions() as $option) {
            $options[$option->getName()] = [
                'shortcut' => $option->getShortcut() ?? '',
                'acceptValue' => $option->acceptValue(),
                'valueRequired' => $option->isValueRequired(),
                'array' => $option->isArray(),
            ];
        }
        ksort($arguments);
        ksort($options);

        return [$names[0] => ['arguments' => $arguments, 'options' => $options]];
    }

    /** @return array<string, string> dotted path of every key of the bundle's configuration tree => node type */
    /**
     * @param class-string<FuzzphonyBundle> $bundleClass
     *
     * @return array<string, string>
     */
    private static function config(string $bundleClass): array
    {
        $tree = new TreeBuilder('fuzzphony');
        $loader = new DefinitionFileLoader($tree, new FileLocator());
        (new \ReflectionClass($bundleClass))->newInstance()->configure(new DefinitionConfigurator($tree, $loader, '', ''));
        $out = [];
        self::walk($tree->buildTree(), '', $out);

        return $out;
    }

    /**
     * The default of every linkage configuration node that has one, as JSON text (the frozen defaults).
     *
     * @param class-string<FuzzphonyBundle> $bundleClass
     *
     * @return array<string, string>
     */
    private static function defaults(string $bundleClass): array
    {
        $tree = new TreeBuilder('fuzzphony');
        $loader = new DefinitionFileLoader($tree, new FileLocator());
        (new \ReflectionClass($bundleClass))->newInstance()->configure(new DefinitionConfigurator($tree, $loader, '', ''));
        $out = [];
        self::walkDefaults($tree->buildTree(), '', $out);

        return $out;
    }

    /** @param array<string, string> $out */
    private static function walkDefaults(NodeInterface $node, string $path, array &$out): void
    {
        $linkage = $path === 'linkage' || str_starts_with($path, 'linkage.');
        if ($linkage && !$node instanceof PrototypedArrayNode && !$node instanceof ArrayNode && $node->hasDefaultValue()) {
            $out[$path] = json_encode($node->getDefaultValue(), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }
        if ($node instanceof PrototypedArrayNode) {
            self::walkDefaults($node->getPrototype(), $path === '' ? '*' : $path . '.*', $out);
        } elseif ($node instanceof ArrayNode) {
            foreach ($node->getChildren() as $name => $child) {
                self::walkDefaults($child, $path === '' ? (string) $name : $path . '.' . $name, $out);
            }
        }
    }

    /** @param array<string, string> $out */
    private static function walk(NodeInterface $node, string $path, array &$out): void
    {
        if ($path !== '') {
            $out[$path] = (new \ReflectionClass($node))->getShortName();
        }
        if ($node instanceof PrototypedArrayNode) {
            self::walk($node->getPrototype(), $path === '' ? '*' : $path . '.*', $out);
        } elseif ($node instanceof ArrayNode) {
            foreach ($node->getChildren() as $name => $child) {
                self::walk($child, $path === '' ? (string) $name : $path . '.' . $name, $out);
            }
        }
    }

    /** @return array<mixed, mixed> */
    private static function arr(mixed $v): array
    {
        return is_array($v) ? $v : [];
    }

    private static function b(mixed $v): bool
    {
        return $v === true;
    }

    private static function str(mixed $v): string
    {
        return is_string($v) ? $v : '';
    }
}
