<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use SplFileInfo;
use stdClass;
use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Chain;
use EugeneErg\Assert\Expressions\Count;
use EugeneErg\Assert\Expressions\Expression;
use EugeneErg\Assert\Expressions\Length;
use EugeneErg\Assert\Expressions\Literal;
use EugeneErg\Assert\Expressions\Ref;
use EugeneErg\Assert\Rule;
use EugeneErg\Assert\Rules\AllOf;
use EugeneErg\Assert\Rules\AnyOf;
use EugeneErg\Assert\Rules\Each;
use EugeneErg\Assert\Rules\EachKey;
use EugeneErg\Assert\Rules\Keys;
use EugeneErg\Assert\Rules\Makes;
use EugeneErg\Assert\Rules\Nested;
use EugeneErg\Assert\Rules\Not;
use EugeneErg\Assert\Rules\Predicate;
use EugeneErg\Assert\Rules\Sequence;
use EugeneErg\Assert\Rules\When;
use EugeneErg\AssertHttp\Attributes\Body;
use EugeneErg\AssertHttp\Attributes\Location;
use EugeneErg\AssertHttp\Fields;
use EugeneErg\RegularExpression\RegularExpression;
use ReflectionAttribute;

/**
 * Walks a rule and writes what it says about the data into shapes.
 *
 * @internal
 */
final class Collector
{
    /** JSON types by the type names of Assert */
    private const array TYPES = [
        'int' => ['integer'],
        'float' => ['number'],
        'numeric' => ['number'],
        'string' => ['string'],
        'bool' => ['boolean'],
        'array' => ['array', 'object'],
        'list' => ['array'],
        'iterable' => ['array', 'object'],
        'object' => ['object'],
        'null' => ['null'],
        'scalar' => ['string', 'number', 'boolean'],
        'mixed' => ['string', 'number', 'boolean', 'array', 'object', 'null'],
    ];

    /** rules that are a format of JSON Schema */
    private const array FORMATS = [
        'uuid' => 'uuid',
        'url' => 'uri',
        'hostname' => 'hostname',
        'uri' => 'uri',
        'uriReference' => 'uri-reference',
        'date' => 'date',
        'dateTime' => 'date-time',
        'time' => 'time',
        'duration' => 'duration',
        'jsonPointer' => 'json-pointer',
        'base64' => 'byte',
    ];

    /** rules that are a pattern of JSON Schema: ECMA patterns, the same strings as the rules take */
    private const array PATTERNS = [
        'digits' => '^[0-9]+$',
        'slug' => '^[a-z0-9]+(?:-[a-z0-9]+)*$',
        'hexColor' => '^#(?:[0-9A-Fa-f]{3,4}|[0-9A-Fa-f]{6}|[0-9A-Fa-f]{8})$',
        'ulid' => '^[0-7][0-9A-HJKMNP-TV-Za-hjkmnp-tv-z]{25}$',
        'semver' => '^(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*)(?:\.(?:0|[1-9]\d*|\d*[A-Za-z-][0-9A-Za-z-]*))*)?(?:\+[0-9A-Za-z-]+(?:\.[0-9A-Za-z-]+)*)?$',
    ];

    /** the keys of JSON that PHP makes integers */
    private const string INTEGER_KEY = '^(?:0|-?[1-9][0-9]*)$';

    /** formats of dateFormat() that JSON Schema names */
    private const array DATE_FORMATS = ['Y-m-d' => 'date', 'Y-m-d\TH:i:sP' => 'date-time', 'H:i:s' => 'time'];

    /** @var list<Unexpressed> */
    public array $unexpressed = [];

    /** @var list<Note> */
    public array $notes = [];

    /** @var array<class-string, Shape> the classes met, each described once */
    public array $classes = [];

    public function visit(Rule $rule, Shape $node, Scope $scope): void
    {
        match (true) {
            $rule instanceof Chain => $this->chain($rule, $node, $scope),
            $rule instanceof AllOf, $rule instanceof Sequence => $this->all($rule->rules, $node, $scope),
            $rule instanceof AnyOf => $node->free($node->anyOf !== [])->anyOf = array_map(
                fn(Rule $alternative): Shape => $this->fresh($alternative, $scope),
                $rule->rules,
            ),
            $rule instanceof Not => $this->not($rule->rule, $node, $scope),
            $rule instanceof When => $this->when($rule, $node, $scope),
            $rule instanceof Each => $this->each($rule, $node, $scope),
            $rule instanceof EachKey => $this->eachKey($rule, $node, $scope),
            $rule instanceof Keys => $this->keys($rule, $node, $scope),
            $rule instanceof Nested => $this->nested($rule, $node, $scope),
            $rule instanceof Predicate => $this->predicate($rule, $node, $scope),
            // what a method of #[FromData] refuses only its code tells, as of any callback; nothing is run here
            $rule instanceof Makes => $this->predicate(Assert::callback($rule->subject, \boolval(...)), $node, $scope),
            default => $this->skip($scope->label([]), $rule::class, 'a rule of its own'),
        };
    }

    /**
     * @param list<Rule> $rules
     */
    private function all(array $rules, Shape $node, Scope $scope): void
    {
        foreach ($rules as $rule) {
            $this->visit($rule, $node, $scope);
        }
    }

    private function fresh(Rule $rule, Scope $scope): Shape
    {
        $shape = new Shape();
        $this->visit($rule, $shape, $scope);

        return $shape;
    }

    /**
     * The shape of a rule, or null when some of the rule stayed out of it.
     */
    private function whole(Rule $rule, Scope $scope, string $code, string $reason): ?Shape
    {
        $before = \count($this->unexpressed);
        $shape = $this->fresh($rule, $scope);

        if (\count($this->unexpressed) === $before) {
            return $shape;
        }

        $this->skip($scope->label([]), $code, $reason);

        return null;
    }

    private function chain(Chain $chain, Shape $node, Scope $scope): void
    {
        $path = self::path($chain->root);

        if ($path !== null && $chain->nullable) {
            self::at($node, $path)->nullable = true;
        }

        $this->all($chain->rules, $node, $path !== null && ($chain->optional || $chain->nullable) ? $scope->optional($path) : $scope);
    }

    private function not(Rule $rule, Shape $node, Scope $scope): void
    {
        // not(empty(x)): the common "must not be empty"
        if ($rule instanceof Predicate && $rule->code === 'empty' && ($path = self::path(self::subject($rule))) !== null) {
            self::at($node, $path)->nonEmpty = true;
            $this->require($node, $path, $scope);

            return;
        }

        // not(blank(x)): some text, a character that is not white space
        if ($rule instanceof Predicate && $rule->code === 'blank' && ($path = self::path(self::subject($rule))) !== null) {
            $this->ecma(self::at($node, $path), '\S');
            $this->require($node, $path, $scope);

            return;
        }

        // a part left out of "not" would make it reject more than the rule does
        $not = $this->whole($rule, $scope->withoutRequired(), 'not', 'the negation of a rule JSON Schema cannot say whole');

        if ($not !== null) {
            $node->free($node->not !== null)->not = $not;
        }
    }

    /**
     * Whether the rule wants an object no JSON becomes: of an enum, a date or a class, and not any object at all.
     */
    private static function isMade(Rule $rule): bool
    {
        if ($rule instanceof When) {
            return self::isMade($rule->then);
        }

        $class = $rule instanceof Predicate && $rule->code === 'type' ? $rule->options['type'] ?? null : null;

        return $rule instanceof Nested
            || (\is_string($class) && $class !== stdClass::class && (class_exists($class) || interface_exists($class)));
    }

    private function when(When $when, Shape $node, Scope $scope): void
    {
        $condition = $when->condition;

        // optional($ref, $rule) is when(exists($ref), $rule)
        if ($when->else === null && $condition instanceof Predicate && $condition->code === 'exists'
            && ($path = self::path(self::subject($condition))) !== null) {
            $this->visit($when->then, $node, $scope->optional($path));

            return;
        }

        $type = $condition instanceof Predicate && $condition->code === 'type' ? $condition->options : null;

        // what a class of attributes makes of a value: itself if it is made already, the value otherwise
        if ($when->else !== null && $type === ['type' => 'object'] && self::isMade($when->then)) {
            $this->visit($when->else, $node, $scope);

            return;
        }

        // a class with a method of #[FromData]: its properties, or the value the method takes
        if ($when->else !== null && $type === ['type' => 'array|object'] && $when->then instanceof Nested) {
            $this->visit(new AnyOf($when->then, $when->else), $node, $scope);

            return;
        }

        // a part left out of the condition would apply "then" where the rule does not
        $if = $this->whole($condition, $scope->withoutRequired(), 'when', 'a condition JSON Schema cannot say whole');

        if ($if === null) {
            return;
        }

        $target = $node->free($node->if !== null);
        $target->if = $if;
        $target->then = $this->fresh($when->then, $scope);
        $target->else = $when->else === null ? null : $this->fresh($when->else, $scope);
    }

    private function each(Each $each, Shape $node, Scope $scope): void
    {
        $path = $each->subject->level === 0 ? $each->subject->path : null;

        if ($path === null) {
            $this->skip($scope->label([]), $each->some ? 'some' : 'each', 'an element of a value outside the one checked');

            return;
        }

        $target = self::at($node, $path);
        $this->require($node, $path, $scope);
        $elements = $this->fresh($each->rule, $scope->element($path));

        if ($each->some) {
            $target->contains = $elements;
        } else {
            $target->items = $elements;
        }
    }

    /**
     * The keys of an object: propertyNames. A key of JSON is a string; PHP makes one of digits an integer.
     */
    private function eachKey(EachKey $each, Shape $node, Scope $scope): void
    {
        $path = $each->subject->level === 0 ? $each->subject->path : null;

        if ($path === null) {
            $this->skip($scope->label([]), 'eachKey', 'a key of a value outside the one checked');

            return;
        }

        $target = self::at($node, $path);
        $this->require($node, $path, $scope);
        $keys = $this->fresh($each->rule, $scope->element($path));
        $types = $keys->types ?? ['string'];

        if (!\in_array('string', $types, true)) {
            // an integer key is a string of digits in JSON
            if ($types !== ['integer'] || $keys->minimum !== null || $keys->maximum !== null || $keys->multipleOf !== null) {
                $this->skip($scope->label([...$path, '*']), 'eachKey', 'a key of JSON is a string, and only an integer key is a pattern of it');

                return;
            }

            $keys->pattern = self::INTEGER_KEY;
        } elseif (!\in_array('integer', $types, true) && $keys->types !== null) {
            // a string key, not an integer one: PHP makes a key of digits an integer
            $digits = new Shape();
            $digits->types = ['string'];
            $digits->pattern = self::INTEGER_KEY;
            $keys->free($keys->not !== null)->not = $digits;
        }

        $keys->types = ['string'];
        $keys->enum = $keys->enum === null ? null : array_map(static fn(mixed $key): mixed => \is_int($key) ? (string) $key : $key, $keys->enum);
        $target->propertyNames = $keys;
    }

    /**
     * A class: its schema stands at the subject; the class itself is described once, under its own name.
     */
    private function nested(Nested $nested, Shape $node, Scope $scope): void
    {
        if ($nested->subject->level !== 0) {
            $this->skip($scope->label([]), 'attributes', 'a value outside the one checked');

            return;
        }

        if (self::isFile($nested->class)) {
            // a file is no class of the data: it is the bytes of a part of multipart/form-data
            // (it stands for an element of #[Each]: whether it is there is the rule of the list)
            self::file(self::at($node, $nested->subject->path));

            return;
        }

        self::at($node, $nested->subject->path)->class = $nested->class;
        $this->require($node, $nested->subject->path, $scope);

        if (!isset($this->classes[$nested->class])) {
            // set before the rules are read: a class that holds itself meets itself there
            $this->classes[$nested->class] = $shape = new Shape();
            $shape->restrictTypes(['object']);
            $rule = $nested->rule();

            if ($rule !== null) {
                $this->visit($rule, $shape, new Scope(prefix: self::name($nested->class)));
            }

            // a key with a default may be left out: it takes the default
            $defaults = $nested->defaults();
            $required = [];

            foreach ($shape->required as $key) {
                if (!\array_key_exists($key, $defaults)) {
                    $required[] = $key;
                }
            }

            $shape->required = $required;

            foreach ($defaults as $key => $default) {
                if (isset($shape->properties[$key])) {
                    $shape->properties[$key]->default = DefaultValue::of($default);
                }
            }

            foreach (Fields::of($nested->class) as [$key, $member]) {
                // a field of the path, the query... or the whole body: the parameter or the body has the description
                if (isset($shape->properties[$key])
                    && $member->getAttributes(Location::class, ReflectionAttribute::IS_INSTANCEOF) === []
                    && $member->getAttributes(Body::class) === []) {
                    $shape->properties[$key]->description = FieldDoc::of($nested->class, $member);
                }
            }
        }
    }

    /**
     * The short name of a class, as components name schemas: Order.
     *
     * @param class-string $class
     */
    public static function name(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    private function keys(Keys $keys, Shape $node, Scope $scope): void
    {
        if ($keys->subject->level !== 0) {
            $this->skip($scope->label([]), 'keys', 'a value outside the one checked');

            return;
        }

        $target = self::at($node, $keys->subject->path);
        $target->restrictTypes(['object']);
        $this->require($node, $keys->subject->path, $scope);

        foreach ($keys->required as $key) {
            $target->property((string) $key);
            $target->require((string) $key);
        }

        foreach ($keys->optional as $key) {
            $target->property((string) $key);
        }

        $target->additionalProperties = $keys->extra;
    }

    private function predicate(Predicate $predicate, Shape $node, Scope $scope): void
    {
        $subject = self::subject($predicate);

        if ($subject instanceof Literal) {
            return; // about a value given in the rule, not about the data
        }

        [$path, $measure] = match (true) {
            $subject instanceof Length => [self::path($subject->of), 'length'],
            $subject instanceof Count => [self::path($subject->of), 'count'],
            default => [self::path($subject), null],
        };

        if ($path === null) {
            $this->skip($scope->label([]), $predicate->code, 'a value outside the one checked');

            return;
        }

        $arguments = [];

        foreach (\array_slice($predicate->operands, 1, null, true) as $name => $operand) {
            if (!$operand instanceof Literal) {
                $this->skip($scope->label($path), $predicate->code, 'a comparison with another value of the data');

                return;
            }

            $arguments[$name] = $operand->value;
        }

        $target = self::at($node, $path);

        if ($this->describe($predicate, $target, $measure, $arguments, $scope->label($path)) && !self::passesNull($predicate, $arguments)) {
            $this->require($node, $path, $scope);
        }
    }

    /**
     * @param array<string, mixed> $arguments the literal operands other than the subject
     *
     * @return bool whether the rule was written into the shape
     */
    private function describe(Predicate $predicate, Shape $target, ?string $measure, array $arguments, string $label): bool
    {
        $code = $predicate->code;
        $options = $predicate->options;

        if ($measure !== null && !\in_array($code, ['lessThan', 'lessThanOrEqual', 'greaterThan', 'greaterThanOrEqual', 'between', 'equal'], true)) {
            return $this->skip($label, $code, 'a rule about the ' . $measure);
        }

        return match ($code) {
            'exists' => true,
            'type' => $this->type(\is_string($options['type'] ?? null) ? $options['type'] : '', $target, $label),
            'lessThan' => $this->bound($target, $measure, $arguments['limit'] ?? null, false, true, $label, $code),
            'lessThanOrEqual' => $this->bound($target, $measure, $arguments['limit'] ?? null, false, false, $label, $code),
            'greaterThan' => $this->bound($target, $measure, $arguments['limit'] ?? null, true, true, $label, $code),
            'greaterThanOrEqual' => $this->bound($target, $measure, $arguments['limit'] ?? null, true, false, $label, $code),
            'between' => $this->bound($target, $measure, $arguments['from'] ?? null, true, ($options['fromInclusive'] ?? true) === false, $label, $code)
                && $this->bound($target, $measure, $arguments['to'] ?? null, false, ($options['toInclusive'] ?? true) === false, $label, $code),
            'equal' => match (true) {
                $measure !== null => $this->exact($target, $measure, $arguments['expected'] ?? null, $label, $code),
                ($options['strict'] ?? false) !== true => $this->skip($label, $code, 'a loose comparison'),
                default => $this->enum($target, [$arguments['expected'] ?? null], $label, $code),
            },
            'in' => match (true) {
                ($options['strict'] ?? false) !== true => $this->skip($label, $code, 'a loose comparison'),
                \is_array($arguments['choices'] ?? null) => $this->enum($target, $arguments['choices'], $label, $code),
                default => $this->skip($label, $code, 'choices that are not an array'),
            },
            'regex' => $this->pattern($target, $arguments['pattern'] ?? null, $label),
            'digits', 'slug', 'hexColor', 'ulid', 'semver' => $this->ecma($target, self::PATTERNS[$code]),
            'alpha', 'alphanumeric' => ($options['unicode'] ?? null) === true
                ? $this->skip($label, $code, 'letters of every alphabet, which a pattern of JSON Schema cannot rely on')
                : $this->ecma($target, $code === 'alpha' ? '^[A-Za-z]+$' : '^[A-Za-z0-9]+$'),
            'startsWith' => $this->affix($target, $arguments['prefix'] ?? null, '^%s', $label, $code),
            'endsWith' => $this->affix($target, $arguments['suffix'] ?? null, '%s$', $label, $code),
            'contains' => $this->affix($target, $arguments['needle'] ?? null, '%s', $label, $code),
            'ip' => match ($options['version'] ?? null) {
                4 => $this->format($target, 'ipv4'),
                6 => $this->format($target, 'ipv6'),
                default => $this->formats($target, ['ipv4', 'ipv6']),
            },
            'multipleOf' => $this->multipleOf($target, $arguments['divisor'] ?? null, $label),
            'unique' => $this->unique($target),
            'email' => $this->format($target, ($options['unicode'] ?? false) === true ? 'idn-email' : 'email'),
            'uuid', 'url', 'hostname', 'uri', 'uriReference', 'date', 'dateTime', 'time', 'duration', 'jsonPointer', 'base64' => $this->format($target, self::FORMATS[$code]),
            'dateFormat' => \is_string($options['format'] ?? null) && isset(self::DATE_FORMATS[$options['format']])
                ? $this->format($target, self::DATE_FORMATS[$options['format']])
                : $this->skip($label, $code, 'a date format JSON Schema has no name for'),
            default => $this->skip($label, $code, 'no JSON Schema keyword says it'),
        };
    }

    /**
     * A file the request carries: an SplFileInfo — a Symfony UploadedFile, a Laravel one — or a PSR-7 one.
     */
    private static function isFile(string $class): bool
    {
        return is_a($class, SplFileInfo::class, true) || is_a($class, 'Psr\Http\Message\UploadedFileInterface', true);
    }

    private static function file(Shape $target): void
    {
        $target->restrictTypes(['string']);
        $target->file = true;
    }

    private function type(string $type, Shape $target, string $label): bool
    {
        $types = [];

        foreach (explode('|', $type) as $name) {
            // a file is a string of bytes
            $file = self::isFile($name);
            $target->file = $target->file || $file;
            $mapped = $file ? ['string'] : self::TYPES[$name] ?? null;

            if ($mapped === null) {
                return $this->skip($label, 'type', 'a class, which JSON has no type for');
            }

            foreach ($mapped as $json) {
                if (!\in_array($json, $types, true)) {
                    $types[] = $json;
                }
            }
        }

        $target->restrictTypes($types);

        return true;
    }

    private function bound(Shape $target, ?string $measure, mixed $limit, bool $lower, bool $exclusive, string $label, string $code): bool
    {
        if (!\is_int($limit) && !\is_float($limit)) {
            return $this->skip($label, $code, 'a comparison with something other than a number');
        }

        if ($measure !== null) {
            // counts are whole numbers: "less than 5" is "at most 4", "greater than 2.5" is "at least 3"
            $bound = $lower
                ? (int) ($exclusive ? floor($limit) + 1 : ceil($limit))
                : (int) ($exclusive ? ceil($limit) - 1 : floor($limit));

            if ($measure === 'length') {
                $target->restrictTypes(['string']);
                $lower ? $target->minLength = max($target->minLength ?? 0, $bound) : $target->maxLength = min($target->maxLength ?? $bound, $bound);
            } else {
                $lower ? $target->minCount = max($target->minCount ?? 0, $bound) : $target->maxCount = min($target->maxCount ?? $bound, $bound);
            }

            return true;
        }

        $target->restrictTypes(['number']);

        if ($lower) {
            $target->minimum = $limit;
            $target->exclusiveMinimum = $exclusive;
        } else {
            $target->maximum = $limit;
            $target->exclusiveMaximum = $exclusive;
        }

        return true;
    }

    private function exact(Shape $target, string $measure, mixed $expected, string $label, string $code): bool
    {
        return \is_int($expected)
            ? $this->bound($target, $measure, $expected, true, false, $label, $code) && $this->bound($target, $measure, $expected, false, false, $label, $code)
            : $this->skip($label, $code, 'a ' . $measure . ' equal to something other than a whole number');
    }

    /**
     * @param array<mixed> $values
     */
    private function enum(Shape $target, array $values, string $label, string $code): bool
    {
        $scalars = [];

        foreach ($values as $value) {
            if ($value !== null && !\is_scalar($value)) {
                return $this->skip($label, $code, 'a value that is not a scalar');
            }

            $scalars[] = $value;
        }

        $kept = [];

        foreach ($target->enum ?? $scalars as $value) {
            if (\in_array($value, $scalars, true)) {
                $kept[] = $value;
            }
        }

        $target->enum = $kept;

        return true;
    }

    /**
     * A PCRE pattern as one of ECMA-262, or left out with what has no equivalent.
     */
    private function pattern(Shape $target, mixed $pattern, string $label): bool
    {
        $ecma = EcmaPattern::of($pattern);

        if (\is_string($ecma)) {
            return $this->skip($label, 'regex', $ecma);
        }

        foreach ($ecma->notes as $message) {
            $this->notes[] = new Note($label, 'regex', $message);
        }

        return $this->ecma($target, $ecma->pattern, $ecma->regex);
    }

    private function format(Shape $target, string $format): bool
    {
        $target->restrictTypes(['string']);
        // a second format goes into a part: formats look at strings only, so the part needs no type
        $target->free($target->format !== null)->format = $format;

        return true;
    }

    /**
     * One of the formats: the alternatives of a part, which look at strings only.
     *
     * @param non-empty-list<string> $formats
     */
    private function formats(Shape $target, array $formats): bool
    {
        $target->restrictTypes(['string']);
        $target->free($target->anyOf !== [])->anyOf = array_map(static function (string $format): Shape {
            $shape = new Shape();
            $shape->format = $format;

            return $shape;
        }, $formats);

        return true;
    }

    /**
     * An ECMA pattern; a second one goes into a part: gluing two into one renumbers the groups of the
     * second, and its backreferences would point into the first.
     */
    private function ecma(Shape $target, string $pattern, ?RegularExpression $source = null): bool
    {
        // a shape with a pattern is of strings already
        $target = $target->free($target->pattern !== null);
        $target->restrictTypes(['string']);
        $target->pattern = $pattern;
        $target->source = $source;

        return true;
    }

    /**
     * A literal string at the start, at the end or anywhere, as an ECMA pattern.
     */
    private function affix(Shape $target, mixed $text, string $place, string $label, string $code): bool
    {
        if (!\is_string($text)) {
            return $this->skip($label, $code, 'an operand that is not a string');
        }

        return $this->ecma($target, \sprintf($place, preg_replace('/[\\\^$.*+?()[\]{}|\/]/', '\\\$0', $text)));
    }

    private function multipleOf(Shape $target, mixed $divisor, string $label): bool
    {
        if ((!\is_int($divisor) && !\is_float($divisor)) || $divisor <= 0) {
            return $this->skip($label, 'multipleOf', 'a divisor that is not a number greater than 0');
        }

        $target->restrictTypes(['number']);
        $target->multipleOf = $divisor;

        return true;
    }

    private function unique(Shape $target): bool
    {
        $target->restrictTypes(['array']);
        $target->uniqueItems = true;

        return true;
    }

    /**
     * Marks every key on the path as required, unless the scope lets it be missing.
     *
     * @param list<int|string> $path
     */
    private function require(Shape $node, array $path, Scope $scope): void
    {
        $parent = $node;

        foreach ($path as $index => $key) {
            if (!$scope->mayBeMissing(\array_slice($path, 0, $index + 1))) {
                $parent->require((string) $key);
            }

            $parent = $parent->property((string) $key);
        }
    }

    private function skip(string $path, string $rule, string $reason): false
    {
        $this->unexpressed[] = new Unexpressed($path, $rule, $reason);

        return false;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private static function passesNull(Predicate $predicate, array $arguments): bool
    {
        return match ($predicate->code) {
            'type' => \is_string($predicate->options['type'] ?? null)
                && array_intersect(explode('|', $predicate->options['type']), ['null', 'mixed']) !== [],
            'equal' => \array_key_exists('expected', $arguments) && $arguments['expected'] === null,
            'in' => \is_array($arguments['choices'] ?? null) && \in_array(null, $arguments['choices'], true),
            default => false,
        };
    }

    private static function subject(Predicate $predicate): Expression
    {
        return array_values($predicate->operands)[0];
    }

    /**
     * The path of a reference to the value being checked or to a key inside it; null for anything else.
     *
     * @return null|list<int|string>
     */
    private static function path(Expression $expression): ?array
    {
        return $expression instanceof Ref && $expression->level === 0 ? $expression->path : null;
    }

    /**
     * @param list<int|string> $path
     */
    private static function at(Shape $node, array $path): Shape
    {
        foreach ($path as $key) {
            $node = $node->property((string) $key);
        }

        return $node;
    }
}
