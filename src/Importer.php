<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Chain;
use EugeneErg\Assert\Expressions\Ref;
use EugeneErg\Assert\Rule;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractConditionSchema;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractEnumSchema;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractValues;
use EugeneErg\OpenApi\Components\Schemas\Abstract\DeferredSchema;
use EugeneErg\OpenApi\Components\Schemas\Array\Schema as ArraySchema;
use EugeneErg\OpenApi\Components\Schemas\Boolean\EnumSchema as BooleanEnum;
use EugeneErg\OpenApi\Components\Schemas\Boolean\Schema as BooleanSchema;
use EugeneErg\OpenApi\Components\Schemas\Integer\Schema as IntegerSchema;
use EugeneErg\OpenApi\Components\Schemas\Null\Schema as NullSchema;
use EugeneErg\OpenApi\Components\Schemas\Number\Schema as NumberSchema;
use EugeneErg\OpenApi\Components\Schemas\Object\Schema as ObjectSchema;
use EugeneErg\OpenApi\Components\Schemas\String\Schema as StringSchema;
use Closure;

/**
 * Turns a schema into rules, and notes what of the schema the rules cannot say.
 *
 * The rules are chains, as one writes them by hand: Assert::key('age')->optional()->isInteger().
 *
 * @internal
 */
final class Importer
{
    /** formats that only describe a value: no rule checks them */
    /** the keys of JSON that PHP makes integers: the pattern of JSON Schema, and the same for preg_match() */
    private const string INTEGER_KEY_PATTERN = '^(?:0|-?[1-9][0-9]*)$';

    private const string INTEGER_KEY = '/^(?:0|-?[1-9][0-9]*)$/';

    private const array ANNOTATIONS = ['int64', 'float', 'double', 'binary', 'password'];

    /** @var list<Unexpressed> */
    public array $unexpressed = [];

    /** @var list<int> the schemas being imported, by object id: a schema met again inside itself is recursive */
    private array $open = [];

    /**
     * The chain with the rules of a schema added, or null when the schema adds none.
     *
     * @param Chain            $chain  a chain over the value at $path
     * @param list<int|string> $path   the path of the value from the current root
     * @param string           $prefix the path of the current root, as in messages: "items.*"
     */
    public function chain(AbstractSchema $schema, Chain $chain, array $path, string $prefix): ?Chain
    {
        if ($schema instanceof DeferredSchema) {
            $schema = $schema->resolve();
        }

        $id = spl_object_id($schema);

        if (\in_array($id, $this->open, true)) {
            $this->skip($path, $prefix, '$ref', 'a schema that contains itself');

            return null;
        }

        $this->open[] = $id;
        $result = $this->composition($schema, $this->own($schema, $chain, $path, $prefix), $path, $prefix);
        array_pop($this->open);

        return \count($result->rules) === \count($chain->rules) ? null : $result;
    }

    /**
     * A chain over the value at $path, with no rules yet.
     *
     * @param list<int|string> $path
     */
    public static function start(array $path): Chain
    {
        return $path === [] ? Assert::that(Assert::value()) : Assert::key(...$path);
    }

    /**
     * A rule that holds for anything: what an empty schema says.
     *
     * @param list<int|string> $path
     */
    public static function anything(array $path): Rule
    {
        return self::start($path)->type('mixed');
    }

    /**
     * The type of the schema and its keywords.
     *
     * @param list<int|string> $path
     */
    private function own(AbstractSchema $schema, Chain $chain, array $path, string $prefix): Chain
    {
        if ($schema instanceof BooleanEnum) {
            return $chain->equal($schema->value);
        }

        if ($schema instanceof AbstractEnumSchema) {
            $values = self::native($schema->enums);

            return $chain->in($schema->nullable ? [...$values, null] : $values);
        }

        $typed = match (true) {
            $schema instanceof StringSchema => ['string', fn(Chain $chain): Chain => $this->string($schema, $chain, $path, $prefix)],
            $schema instanceof IntegerSchema => ['int', fn(Chain $chain): Chain => $this->number($schema, $chain, $path, $prefix)],
            $schema instanceof NumberSchema => ['int|float', fn(Chain $chain): Chain => $this->number($schema, $chain, $path, $prefix)],
            $schema instanceof BooleanSchema => ['bool', static fn(Chain $chain): Chain => $chain],
            $schema instanceof NullSchema => ['null', static fn(Chain $chain): Chain => $chain],
            $schema instanceof ArraySchema => ['array', fn(Chain $chain): Chain => $this->array($schema, $chain, $path, $prefix)],
            $schema instanceof ObjectSchema => ['array|object', fn(Chain $chain): Chain => $this->object($schema, $chain, $path, $prefix)],
            default => null,
        };

        if ($typed === null) {
            return $chain;
        }

        [$type, $constrain] = $typed;

        // a keyword without a declared type checks only values of its type
        if ($schema->type === null) {
            $constrained = $constrain(self::start($path));

            return $constrained->rules === [] ? $chain : $chain->rule(Assert::when(Assert::type(self::ref($path), $type), $constrained));
        }

        return $constrain(($schema->nullable && !$schema instanceof NullSchema ? $chain->nullable() : $chain)->type($type));
    }

    /**
     * @param list<int|string> $path
     */
    private function string(StringSchema $schema, Chain $chain, array $path, string $prefix): Chain
    {
        if ($schema->pattern !== null) {
            // an ECMA pattern searches the string, as preg_match() does; only the delimiter needs escaping.
            // D: an ECMA $ is the end of the string, a PCRE $ also matches before a final newline
            $chain = $chain->matchesRegularExpression('~' . preg_replace('/(?<!\\\)((?:\\\\\\\)*)~/', '$1\~', $schema->pattern) . '~Du');
        }

        $chain = $this->format($schema->format, $chain, $path, $prefix, [
            'email' => static fn(Chain $chain): Chain => $chain->email(),
            'idn-email' => static fn(Chain $chain): Chain => $chain->email(true),
            'uuid' => static fn(Chain $chain): Chain => $chain->uuid(),
            'date' => static fn(Chain $chain): Chain => $chain->date(),
            'date-time' => static fn(Chain $chain): Chain => $chain->dateTime(),
            'time' => static fn(Chain $chain): Chain => $chain->time(),
            'duration' => static fn(Chain $chain): Chain => $chain->duration(),
            'ipv4' => static fn(Chain $chain): Chain => $chain->ip(4),
            'ipv6' => static fn(Chain $chain): Chain => $chain->ip(6),
            'hostname' => static fn(Chain $chain): Chain => $chain->hostname(),
            'uri' => static fn(Chain $chain): Chain => $chain->uri(),
            'uri-reference' => static fn(Chain $chain): Chain => $chain->uriReference(),
            'json-pointer' => static fn(Chain $chain): Chain => $chain->jsonPointer(),
            'byte' => static fn(Chain $chain): Chain => $chain->base64(),
        ]);

        return self::bounds($chain->length(), $schema->minLength, $schema->maxLength, $chain);
    }

    /**
     * @param list<int|string> $path
     */
    private function number(IntegerSchema|NumberSchema $schema, Chain $chain, array $path, string $prefix): Chain
    {
        if ($schema->minimum !== null) {
            $chain = $schema->exclusiveMinimum ? $chain->greaterThan($schema->minimum) : $chain->greaterThanOrEqual($schema->minimum);
        }

        if ($schema->maximum !== null) {
            $chain = $schema->exclusiveMaximum ? $chain->lessThan($schema->maximum) : $chain->lessThanOrEqual($schema->maximum);
        }

        if ($schema->multipleOf !== null) {
            $chain = $chain->multipleOf($schema->multipleOf);
        }

        return $this->format($schema->format, $chain, $path, $prefix, [
            'int32' => static fn(Chain $chain): Chain => $chain->between(-2_147_483_648, 2_147_483_647),
        ]);
    }

    /**
     * @param list<int|string> $path
     */
    private function array(ArraySchema $schema, Chain $chain, array $path, string $prefix): Chain
    {
        $elements = self::label([...$path, '*'], $prefix);
        $items = $schema->items === null ? null : $this->chain($schema->items, self::start([]), [], $elements);

        if ($items !== null) {
            $chain = $chain->each($items);
        }

        if ($schema->contains !== null) {
            $chain = $chain->some($this->chain($schema->contains, self::start([]), [], $elements) ?? self::anything([]));
        }

        if ($schema->uniqueItems) {
            $chain = $chain->unique();
        }

        foreach ([
            'prefixItems' => $schema->prefixItems->items !== [],
            'minContains' => $schema->minContains !== null,
            'maxContains' => $schema->maxContains !== null,
            'unevaluatedItems' => $schema->unevaluatedItems !== null,
        ] as $keyword => $used) {
            if ($used) {
                $this->skip($path, $prefix, $keyword, 'Assert has no rule for it');
            }
        }

        return self::bounds($chain->count(), $schema->minItems, $schema->maxItems, $chain);
    }

    /**
     * @param list<int|string> $path
     */
    private function object(ObjectSchema $schema, Chain $chain, array $path, string $prefix): Chain
    {
        $rules = $required = $optional = [];

        foreach ($schema->properties->items as $key => $property) {
            if ($property->required) {
                $required[] = $key;
            } else {
                $optional[] = $key;
            }
        }

        // closed to other keys, but not when patterns let some in; then required names are all described
        $closed = $schema->additionalProperties === false && $schema->patternProperties->items === [];

        if ($closed) {
            $rules[] = Assert::keys(self::ref($path), $required, $optional);
        }

        foreach ($schema->properties->items as $key => $property) {
            $at = [...$path, $key];
            // a key that may be missing is checked only when present; keys() has reported a missing one already
            $start = $property->required && !$closed ? self::start($at)->exists() : self::start($at)->optional();
            $rule = $this->chain($property->schema, $start, $at, $prefix) ?? ($start->optional ? null : $start);

            if ($rule !== null) {
                $rules[] = $rule;
            }
        }

        foreach ($schema->required->items as $key) {
            $rules[] = self::start([...$path, $key])->exists();
        }

        $keys = $schema->propertyNames === null ? null : $this->names($schema->propertyNames, $path, $prefix);

        if ($keys !== null) {
            $rules[] = Assert::eachKey(self::ref($path), $keys);
        }

        // the schema of values of a map: of every key, when no key is described apart
        $map = $schema->properties->items === [] && $schema->patternProperties->items === [];
        $values = $map && $schema->additionalProperties instanceof AbstractSchema
            ? $this->chain($schema->additionalProperties, self::start([]), [], self::label([...$path, '*'], $prefix))
            : null;

        if ($values !== null) {
            $rules[] = Assert::each(self::ref($path), $values);
        }

        foreach ([
            'additionalProperties' => !$map && $schema->additionalProperties instanceof AbstractSchema,
            'patternProperties' => $schema->patternProperties->items !== [],
            'dependentRequired' => $schema->dependentRequired->items !== [],
            'dependentSchemas' => $schema->dependentSchemas->items !== [],
            'unevaluatedProperties' => $schema->unevaluatedProperties !== null,
        ] as $keyword => $used) {
            if ($used) {
                $this->skip($path, $prefix, $keyword, 'Assert has no rule for it');
            }
        }

        $rule = self::all($rules);

        return self::bounds($chain->count(), $schema->minProperties, $schema->maxProperties, $rule === null ? $chain : $chain->rule($rule));
    }

    /**
     * The chain with the bounds of a length or a count added; the measured chain is used only when there are bounds.
     */
    private static function bounds(Chain $measured, int $min, ?int $max, Chain $chain): Chain
    {
        return match (true) {
            $min > 0 && $max !== null => $measured->between($min, $max),
            $min > 0 => $measured->greaterThanOrEqual($min),
            $max !== null => $measured->lessThanOrEqual($max),
            default => $chain,
        };
    }

    /**
     * @param list<int|string>                     $path
     * @param array<string, Closure(Chain): Chain> $known
     */
    private function format(?string $format, Chain $chain, array $path, string $prefix, array $known): Chain
    {
        if ($format === null || \in_array($format, self::ANNOTATIONS, true)) {
            return $chain;
        }

        if (isset($known[$format])) {
            return $known[$format]($chain);
        }

        $this->skip($path, $prefix, 'format', 'Assert has no rule for the format ' . $format);

        return $chain;
    }

    /**
     * The rule of a key by propertyNames. A key of JSON is a string, and PHP makes one of digits an integer:
     * a schema of strings that leaves such keys out (not: {pattern: INTEGER_KEY}) wants strings only,
     * and a schema of such keys alone wants integers.
     *
     * @param list<int|string> $path
     */
    private function names(AbstractSchema $schema, array $path, string $prefix): ?Rule
    {
        $schema = $schema instanceof DeferredSchema ? $schema->resolve() : $schema;

        if ($schema instanceof AbstractEnumSchema) {
            $values = [];

            foreach (self::native($schema->enums) as $value) {
                $values[] = \is_string($value) && preg_match(self::INTEGER_KEY, $value) === 1 ? (int) $value : $value;
            }

            return self::start([])->in($values);
        }

        $digits = $schema instanceof StringSchema ? $schema->not : null;
        $strict = $digits instanceof StringSchema && $digits->pattern === self::INTEGER_KEY_PATTERN;

        if (!$schema instanceof StringSchema || $schema->allOf->items !== [] || $schema->anyOf->items !== [] || $schema->oneOf->items !== []
            || $schema->if !== null || ($digits !== null && !$strict)) {
            $this->skip($path, $prefix, 'propertyNames', 'Assert checks a key by a schema of strings only');

            return null;
        }

        if ($schema->pattern === self::INTEGER_KEY_PATTERN) {
            return self::start([])->type('int');
        }

        if ($strict) {
            return $this->string($schema, self::start([])->type('string'), $path, $prefix);
        }

        $chain = $this->string($schema, self::start([]), $path, $prefix);

        if ($chain->rules === []) {
            return null;
        }

        $this->skip($path, $prefix, 'propertyNames', 'a key of digits is an integer in PHP: the rules of strings skip it');

        return Assert::when(Assert::isString(Assert::value()), $chain);
    }

    /**
     * allOf, anyOf, oneOf, not and if/then/else.
     *
     * @param list<int|string> $path
     */
    private function composition(AbstractSchema $schema, Chain $chain, array $path, string $prefix): Chain
    {
        if (!$schema instanceof AbstractConditionSchema) {
            return $chain;
        }

        foreach ($schema->allOf->items as $part) {
            $chain = $this->chain($part, $chain, $path, $prefix) ?? $chain;
        }

        foreach (['anyOf' => $schema->anyOf->items, 'oneOf' => $schema->oneOf->items] as $keyword => $alternatives) {
            if ($alternatives === []) {
                continue;
            }

            if ($keyword === 'oneOf') {
                $this->skip($path, $prefix, 'oneOf', 'checked as anyOf: that only one alternative holds is not');
            }

            $chain = $chain->rule(Assert::any(...array_map(
                fn(AbstractSchema $alternative): Rule => $this->chain($alternative, self::start($path), $path, $prefix) ?? self::anything($path),
                $alternatives,
            )));
        }

        // a part left out of "not" or of a condition would turn the rule around: then the whole of it is left out
        if ($schema->not !== null && ($not = $this->whole($schema->not, $path, $prefix, 'not')) !== null) {
            $chain = $chain->rule(Assert::not($not));
        }

        if ($schema->if !== null && ($schema->then !== null || $schema->else !== null)
            && ($condition = $this->whole($schema->if, $path, $prefix, 'if')) !== null) {
            $chain = $chain->rule(Assert::when(
                $condition,
                ($schema->then === null ? null : $this->chain($schema->then, self::start($path), $path, $prefix)) ?? self::anything($path),
                $schema->else === null ? null : $this->chain($schema->else, self::start($path), $path, $prefix),
            ));
        }

        return $chain;
    }

    /**
     * The rule of a schema said whole, or null when a part of it stayed out.
     *
     * @param list<int|string> $path
     */
    private function whole(AbstractSchema $schema, array $path, string $prefix, string $keyword): ?Rule
    {
        $before = \count($this->unexpressed);
        $rule = $this->chain($schema, self::start($path), $path, $prefix);

        if (\count($this->unexpressed) !== $before) {
            $this->skip($path, $prefix, $keyword, 'a part of it has no rule, and without that part it would check the opposite');

            return null;
        }

        return $rule ?? self::anything($path);
    }

    /**
     * @param list<Rule> $rules
     */
    private static function all(array $rules): ?Rule
    {
        return match (\count($rules)) {
            0 => null,
            1 => $rules[0],
            default => Assert::all(...$rules),
        };
    }

    /**
     * @param list<int|string> $path
     */
    private function skip(array $path, string $prefix, string $keyword, string $reason): void
    {
        $this->unexpressed[] = new Unexpressed(self::label($path, $prefix), $keyword, $reason);
    }

    /**
     * @param list<int|string> $path
     */
    private static function label(array $path, string $prefix): string
    {
        return implode('.', array_filter([$prefix, ...$path], static fn(int|string $part): bool => $part !== ''));
    }

    /**
     * @param list<int|string> $path
     */
    private static function ref(array $path): Ref
    {
        return $path === [] ? Assert::value() : Assert::ref(...$path);
    }

    /**
     * The values of an enum as PHP has them after json_decode($json, true).
     *
     * @return array<mixed>
     */
    private static function native(AbstractValues $values): array
    {
        return array_map(static fn(mixed $value): mixed => $value instanceof AbstractValues ? self::native($value) : $value, $values->items);
    }
}
