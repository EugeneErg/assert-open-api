<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\Assert\Chain;
use EugeneErg\Assert\Expressions\ByteLength;
use EugeneErg\Assert\Expressions\Count;
use EugeneErg\Assert\Expressions\Expression;
use EugeneErg\Assert\Expressions\FileSize;
use EugeneErg\Assert\Expressions\ImageSide;
use EugeneErg\Assert\Expressions\Length;
use EugeneErg\Assert\Expressions\Literal;
use EugeneErg\Assert\Expressions\Ref;
use EugeneErg\Assert\Rule;
use EugeneErg\Assert\Rules\AllOf;
use EugeneErg\Assert\Rules\AnyOf;
use EugeneErg\Assert\Rules\Each;
use EugeneErg\Assert\Rules\EachKey;
use EugeneErg\Assert\Rules\Keys;
use EugeneErg\Assert\Rules\Nested;
use EugeneErg\Assert\Rules\Not;
use EugeneErg\Assert\Rules\Predicate;
use EugeneErg\Assert\Rules\Sequence;
use EugeneErg\Assert\Rules\When;
use LogicException;

/**
 * Writes a rule as PHP code: the calls of Assert that build it again.
 *
 * The code uses the class Assert by its short name: put `use EugeneErg\Assert\Assert;` above it.
 * A callback or a rule class of one's own has no code to write: printing it throws.
 */
final readonly class RulePrinter
{
    /** the methods that check one type, by the name of the type */
    private const array TYPES = [
        'string' => 'isString',
        'int' => 'isInt',
        'float' => 'isFloat',
        'bool' => 'isBool',
        'null' => 'isNull',
        'array' => 'isArray',
        'list' => 'isList',
        'object' => 'isObject',
        'iterable' => 'isIterable',
        'callable' => 'isCallable',
        'numeric' => 'isNumeric',
    ];

    /** the options of predicates, in the order of the arguments, with their defaults */
    private const array OPTIONS = [
        'equal' => ['strict' => true],
        'in' => ['strict' => true],
        'between' => ['fromInclusive' => true, 'toInclusive' => true],
        'email' => ['unicode' => false],
        'url' => ['schemes' => ['http', 'https']],
        'dateFormat' => ['format' => null],
        'ip' => ['version' => null],
        'cidr' => ['version' => null],
        'encoding' => ['encoding' => 'UTF-8'],
        'alpha' => ['unicode' => false],
        'alphanumeric' => ['unicode' => false],
        'isbn' => ['type' => null],
        'mimeType' => ['types' => null],
        'extension' => ['extensions' => null],
        'isA' => ['allowString' => false],
        'isSubclassOf' => ['allowString' => false],
    ];

    /** predicates with a method of the same name and no options */
    private const array PLAIN = [
        'exists', 'empty', 'uuid', 'isRegex', 'regex',
        'lessThan', 'lessThanOrEqual', 'greaterThan', 'greaterThanOrEqual',
        'hostname', 'uri', 'uriReference', 'date', 'dateTime', 'time', 'duration', 'jsonPointer', 'json', 'base64', 'ulid',
        'macAddress', 'timezone', 'digits', 'lowercase', 'uppercase', 'blank', 'slug', 'hexColor', 'semver',
        'startsWith', 'endsWith', 'contains', 'multipleOf', 'unique',
        'countryCode', 'currencyCode', 'languageCode', 'iban', 'bic', 'luhn',
    ];

    /**
     * @param int $indent the column the code starts at: lines that follow are indented from it
     *
     * @throws LogicException for a rule that has no code: a callback, a rule class of one's own
     */
    public function print(Rule $rule, int $indent = 0): string
    {
        return self::rule($rule)->render($indent);
    }

    private static function rule(Rule $rule): Code
    {
        return match (true) {
            $rule instanceof Chain => self::chain($rule),
            $rule instanceof Predicate => Code::call('Assert::' . self::method($rule), self::expression(self::subject($rule)), ...self::arguments($rule)),
            $rule instanceof AllOf => Code::call('Assert::all', ...array_map(self::rule(...), $rule->rules)),
            $rule instanceof AnyOf => Code::call('Assert::any', ...array_map(self::rule(...), $rule->rules)),
            $rule instanceof Sequence => Code::call('new \\' . Sequence::class, ...array_map(self::rule(...), $rule->rules)),
            $rule instanceof Not => Code::call('Assert::not', self::rule($rule->rule)),
            $rule instanceof Each => Code::call($rule->some ? 'Assert::some' : 'Assert::each', self::expression($rule->subject), self::rule($rule->rule)),
            $rule instanceof EachKey => Code::call('Assert::eachKey', self::expression($rule->subject), self::rule($rule->rule)),
            $rule instanceof Keys => Code::call('Assert::keys', self::expression($rule->subject), ...self::keys($rule)),
            $rule instanceof When => self::when($rule),
            // the rule a class of attributes is, wherever it stands
            $rule instanceof Nested && $rule->subject->level === 0 && $rule->subject->path === [] => Code::call('Assert::attributes', new Code('\\' . $rule->class . '::class')),
            $rule instanceof Nested => Code::call('new \\' . Nested::class, self::expression($rule->subject), new Code('\\' . $rule->class . '::class')),
            default => throw new LogicException(\sprintf('A rule of class %s has no code to print.', $rule::class)),
        };
    }

    private static function when(When $when): Code
    {
        $condition = $when->condition;

        // optional($ref, $rule) is when(exists($ref), $rule)
        if ($when->else === null && $condition instanceof Predicate && $condition->code === 'exists') {
            return Code::call('Assert::optional', self::expression(self::subject($condition)), self::rule($when->then));
        }

        return Code::call('Assert::when', self::rule($condition), self::rule($when->then), ...($when->else === null ? [] : [self::rule($when->else)]));
    }

    /**
     * A chain as it is written: Assert::key('age')->optional()->isInt().
     */
    private static function chain(Chain $chain): Code
    {
        $root = $chain->root;

        // that(value()) with one predicate about the value: the predicate alone says it shorter
        if (!$chain->optional && !$chain->nullable && \count($chain->rules) === 1 && $chain->rules[0] instanceof Predicate
            && self::same($root, new Ref()) && self::same(self::subject($chain->rules[0]), $root)) {
            return self::rule($chain->rules[0]);
        }

        $code = $root instanceof Ref && $root->level === 0 && $root->path !== []
            ? Code::call('Assert::key', ...array_map(self::value(...), $root->path))
            : Code::call('Assert::that', self::expression($root));

        if ($chain->optional) {
            $code = $code->chain(Code::call('optional'));
        }

        if ($chain->nullable) {
            $code = $code->chain(Code::call('nullable'));
        }

        $subject = $root;

        foreach ($chain->rules as $rule) {
            [$code, $subject] = self::link($code, $subject, $root, $rule);
        }

        return $code;
    }

    /**
     * One rule of a chain: a method of the chain when there is one, ->rule() otherwise.
     *
     * @return array{Code, Expression} the chain, and what its methods check from now on
     */
    private static function link(Code $code, Expression $subject, Expression $root, Rule $rule): array
    {
        // not(empty()) is ->notEmpty()
        $predicate = $rule instanceof Not && $rule->rule instanceof Predicate && $rule->rule->code === 'empty' ? $rule->rule : $rule;

        if ($predicate instanceof Predicate) {
            $of = self::subject($predicate);

            $measures = [
                'length' => new Length($root),
                'byteLength' => new ByteLength($root),
                'count' => new Count($root),
                'fileSize' => new FileSize($root),
                'imageWidth' => new ImageSide($root, 'width'),
                'imageHeight' => new ImageSide($root, 'height'),
            ];

            // ->length() and the like turn the chain to the measure of the value, once
            foreach ($measures as $measure => $measured) {
                if (self::same($subject, $root) && self::same($of, $measured)) {
                    [$code, $subject] = [$code->chain(Code::call($measure)), $measured];
                }
            }

            if (self::same($of, $subject)) {
                $method = $predicate === $rule ? Code::call(self::method($predicate), ...self::arguments($predicate)) : Code::call('notEmpty');

                return [$code->chain($method), $subject];
            }
        }

        $link = match (true) {
            $rule instanceof Each && self::same($rule->subject, $root) => Code::call($rule->some ? 'some' : 'each', self::rule($rule->rule)),
            $rule instanceof Keys && self::same($rule->subject, $root) => Code::call('keys', ...self::keys($rule)),
            default => Code::call('rule', self::rule($rule)),
        };

        return [$code->chain($link), $subject];
    }

    private static function method(Predicate $predicate): string
    {
        $type = $predicate->options['type'] ?? null;

        return match (true) {
            $predicate->code !== 'type' => \in_array($predicate->code, self::PLAIN, true) || isset(self::OPTIONS[$predicate->code])
                ? $predicate->code
                : throw new LogicException(\sprintf('A predicate "%s" has no code to print.', $predicate->code)),
            \is_string($type) && isset(self::TYPES[$type]) => self::TYPES[$type],
            default => 'type',
        };
    }

    /**
     * The arguments after the subject: the other operands, then the options that differ from their defaults.
     *
     * @return list<Code>
     */
    private static function arguments(Predicate $predicate): array
    {
        $type = $predicate->options['type'] ?? null;

        if ($predicate->code === 'type') {
            return \is_string($type) && isset(self::TYPES[$type]) ? [] : [self::value($type)];
        }

        $values = $defaults = [];

        foreach (self::OPTIONS[$predicate->code] ?? [] as $name => $default) {
            $values[] = $predicate->options[$name] ?? $default;
            $defaults[] = $default;
        }

        return [...array_map(self::expression(...), array_values(\array_slice($predicate->operands, 1))), ...self::trimmed($values, $defaults)];
    }

    /**
     * @return list<Code>
     */
    private static function keys(Keys $keys): array
    {
        return self::trimmed([$keys->required, $keys->optional, $keys->extra], [[], [], false]);
    }

    /**
     * Values of arguments, without those at the end that are at their defaults.
     *
     * @param list<mixed> $values
     * @param list<mixed> $defaults
     *
     * @return list<Code>
     */
    private static function trimmed(array $values, array $defaults): array
    {
        while ($values !== [] && $values[\count($values) - 1] === ($defaults[\count($values) - 1] ?? null)) {
            array_pop($values);
        }

        return array_map(self::value(...), $values);
    }

    /**
     * Whether two expressions are the same: they are written the same.
     */
    private static function same(Expression $one, Expression $other): bool
    {
        return self::expression($one)->inline() === self::expression($other)->inline();
    }

    private static function subject(Predicate $predicate): Expression
    {
        return array_values($predicate->operands)[0];
    }

    private static function expression(Expression $expression): Code
    {
        return match (true) {
            $expression instanceof Literal => self::value($expression->value),
            $expression instanceof Length => Code::call('Assert::length', self::expression($expression->of)),
            $expression instanceof ByteLength => Code::call('Assert::byteLength', self::expression($expression->of)),
            $expression instanceof Count => Code::call('Assert::count', self::expression($expression->of)),
            $expression instanceof FileSize => Code::call('Assert::fileSize', self::expression($expression->of)),
            $expression instanceof ImageSide => Code::call($expression->side === 'width' ? 'Assert::imageWidth' : 'Assert::imageHeight', self::expression($expression->of)),
            $expression instanceof Ref && $expression->level === 0 => Code::call($expression->path === [] ? 'Assert::value' : 'Assert::ref', ...array_map(self::value(...), $expression->path)),
            $expression instanceof Ref => Code::call('Assert::parent', ...array_map(self::value(...), $expression->level === 1 && $expression->path === [] ? [] : [$expression->level, ...$expression->path])),
            default => throw new LogicException(\sprintf('An expression of class %s has no code to print.', $expression::class)),
        };
    }

    private static function value(mixed $value): Code
    {
        return match (true) {
            $value === null => new Code('null'),
            \is_bool($value) => new Code($value ? 'true' : 'false'),
            \is_int($value) => new Code((string) $value),
            \is_float($value) => new Code(var_export($value, true)),
            \is_string($value) => new Code(preg_match('/[\x00-\x1F\x7F]/', $value) === 1
                ? '"' . addcslashes($value, "\0..\37\177\\\"\$") . '"'
                : var_export($value, true)),
            \is_array($value) => new Code('', array_map(
                static fn(int|string $key, mixed $item): Code => array_is_list($value) ? self::value($item) : self::value($item)->after(self::value($key)->inline() . ' => '),
                array_keys($value),
                $value,
            ), '[', ']'),
            default => throw new LogicException(\sprintf('A value of type %s has no code to print.', get_debug_type($value))),
        };
    }
}
