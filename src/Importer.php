<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\Assert\Assert;
use EugeneErg\Assert\Expressions\Ref;
use EugeneErg\Assert\Rule;
use EugeneErg\Assert\Rules\Sequence;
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
 * @internal
 */
final class Importer
{
    /** formats that only describe a value: no rule checks them */
    private const array ANNOTATIONS = ['int64', 'float', 'double', 'byte', 'binary', 'password'];

    /** @var list<Unexpressed> */
    public array $unexpressed = [];

    /** @var list<int> the schemas being imported, by object id: a schema met again inside itself is recursive */
    private array $open = [];

    /**
     * The rules of a schema for the value at $path from the current root.
     *
     * @param list<int|string> $path
     * @param string           $prefix the path of the current root, as in messages: "items.*"
     *
     * @return list<Rule>
     */
    public function rules(AbstractSchema $schema, array $path, string $prefix): array
    {
        if ($schema instanceof DeferredSchema) {
            $schema = $schema->resolve();
        }

        $id = spl_object_id($schema);

        if (\in_array($id, $this->open, true)) {
            $this->skip($path, $prefix, '$ref', 'a schema that contains itself');

            return [];
        }

        $this->open[] = $id;
        $rules = [...$this->own($schema, $path, $prefix), ...$this->composition($schema, $path, $prefix)];
        array_pop($this->open);

        return $rules;
    }

    /**
     * Several rules as one: null when there are none.
     *
     * @param list<Rule> $rules
     */
    public static function combine(array $rules): ?Rule
    {
        return $rules === [] ? null : Assert::all(...$rules);
    }

    /**
     * A rule that holds for anything: what an empty schema says.
     */
    public static function anything(Ref $subject): Rule
    {
        return Assert::type($subject, 'mixed');
    }

    /**
     * The rules of the type of the schema and of its keywords.
     *
     * @param list<int|string> $path
     *
     * @return list<Rule>
     */
    private function own(AbstractSchema $schema, array $path, string $prefix): array
    {
        $subject = self::ref($path);

        if ($schema instanceof BooleanEnum) {
            return [Assert::equal($subject, $schema->value)];
        }

        if ($schema instanceof AbstractEnumSchema) {
            $values = self::native($schema->enums);

            return [Assert::in($subject, $schema->nullable ? [...$values, null] : $values)];
        }

        $typed = match (true) {
            $schema instanceof StringSchema => [Assert::isString($subject), $this->string($schema, $path, $prefix)],
            $schema instanceof IntegerSchema => [Assert::isInteger($subject), $this->number($schema, $path, $prefix)],
            $schema instanceof NumberSchema => [Assert::type($subject, 'int|float'), $this->number($schema, $path, $prefix)],
            $schema instanceof BooleanSchema => [Assert::isBool($subject), []],
            $schema instanceof NullSchema => [Assert::isNull($subject), []],
            $schema instanceof ArraySchema => [Assert::isArray($subject), $this->array($schema, $path, $prefix)],
            $schema instanceof ObjectSchema => [Assert::type($subject, 'array|object'), $this->object($schema, $path, $prefix)],
            default => null,
        };

        if ($typed === null) {
            return [];
        }

        [$type, $constraints] = [$typed[0], self::combine($typed[1])];

        // a keyword without a declared type checks only values of its type
        if ($schema->type === null) {
            return $constraints === null ? [] : [Assert::when($type, $constraints)];
        }

        $rule = $constraints === null ? $type : new Sequence($type, $constraints);

        return [$schema->nullable && !$schema instanceof NullSchema ? Assert::when(Assert::not(Assert::isNull($subject)), $rule) : $rule];
    }

    /**
     * @param list<int|string> $path
     *
     * @return list<Rule>
     */
    private function string(StringSchema $schema, array $path, string $prefix): array
    {
        $subject = self::ref($path);
        $rules = [];

        if ($schema->minLength > 0) {
            $rules[] = Assert::greaterThanOrEqual(Assert::length($subject), $schema->minLength);
        }

        if ($schema->maxLength !== null) {
            $rules[] = Assert::lessThanOrEqual(Assert::length($subject), $schema->maxLength);
        }

        if ($schema->pattern !== null) {
            // an ECMA pattern searches the string, as preg_match() does; only the delimiter needs escaping
            $rules[] = Assert::matchesRegularExpression($subject, '~' . preg_replace('/(?<!\\\)((?:\\\\\\\)*)~/', '$1\~', $schema->pattern) . '~u');
        }

        return [...$rules, ...$this->format($schema->format, $subject, $path, $prefix, [
            'email' => static fn(Ref $subject): Rule => Assert::email($subject),
            'idn-email' => static fn(Ref $subject): Rule => Assert::email($subject, true),
            'uuid' => static fn(Ref $subject): Rule => Assert::uuid($subject),
            'date' => static fn(Ref $subject): Rule => Assert::dateFormat($subject, 'Y-m-d'),
        ])];
    }

    /**
     * @param list<int|string> $path
     *
     * @return list<Rule>
     */
    private function number(IntegerSchema|NumberSchema $schema, array $path, string $prefix): array
    {
        $subject = self::ref($path);
        $rules = [];

        if ($schema->minimum !== null) {
            $rules[] = $schema->exclusiveMinimum ? Assert::greaterThan($subject, $schema->minimum) : Assert::greaterThanOrEqual($subject, $schema->minimum);
        }

        if ($schema->maximum !== null) {
            $rules[] = $schema->exclusiveMaximum ? Assert::lessThan($subject, $schema->maximum) : Assert::lessThanOrEqual($subject, $schema->maximum);
        }

        if ($schema->multipleOf !== null) {
            $this->skip($path, $prefix, 'multipleOf', 'Assert has no rule for multiples');
        }

        return [...$rules, ...$this->format($schema->format, $subject, $path, $prefix, [
            'int32' => static fn(Ref $subject): Rule => Assert::between($subject, -2_147_483_648, 2_147_483_647),
        ])];
    }

    /**
     * @param list<int|string> $path
     *
     * @return list<Rule>
     */
    private function array(ArraySchema $schema, array $path, string $prefix): array
    {
        $subject = self::ref($path);
        $rules = $this->count($schema->minItems, $schema->maxItems, $subject);
        $elements = self::label([...$path, '*'], $prefix);

        if ($schema->items !== null) {
            $items = self::combine($this->rules($schema->items, [], $elements));

            if ($items !== null) {
                $rules[] = Assert::each($subject, $items);
            }
        }

        if ($schema->contains !== null) {
            $rules[] = Assert::some($subject, self::combine($this->rules($schema->contains, [], $elements)) ?? self::anything(Assert::value()));
        }

        foreach ([
            'uniqueItems' => $schema->uniqueItems,
            'prefixItems' => $schema->prefixItems->items !== [],
            'minContains' => $schema->minContains !== null,
            'maxContains' => $schema->maxContains !== null,
            'unevaluatedItems' => $schema->unevaluatedItems !== null,
        ] as $keyword => $used) {
            if ($used) {
                $this->skip($path, $prefix, $keyword, 'Assert has no rule for it');
            }
        }

        return $rules;
    }

    /**
     * @param list<int|string> $path
     *
     * @return list<Rule>
     */
    private function object(ObjectSchema $schema, array $path, string $prefix): array
    {
        $subject = self::ref($path);
        $rules = $this->count($schema->minProperties, $schema->maxProperties, $subject);
        $required = $optional = [];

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
            $rules[] = Assert::keys($subject, $required, $optional);
        }

        foreach ($schema->properties->items as $key => $property) {
            $at = [...$path, $key];
            $body = self::combine($this->rules($property->schema, $at, $prefix));

            // a key that may be missing is checked only when present; keys() has reported a missing one already
            if ($property->required && !$closed) {
                $rules[] = $body === null ? Assert::exists(self::ref($at)) : new Sequence(Assert::exists(self::ref($at)), $body);
            } elseif ($body !== null) {
                $rules[] = Assert::optional(self::ref($at), $body);
            }
        }

        foreach ($schema->required->items as $key) {
            $rules[] = Assert::exists(self::ref([...$path, $key]));
        }

        foreach ([
            'additionalProperties' => $schema->additionalProperties instanceof AbstractSchema,
            'patternProperties' => $schema->patternProperties->items !== [],
            'propertyNames' => $schema->propertyNames !== null,
            'dependentRequired' => $schema->dependentRequired->items !== [],
            'dependentSchemas' => $schema->dependentSchemas->items !== [],
            'unevaluatedProperties' => $schema->unevaluatedProperties !== null,
        ] as $keyword => $used) {
            if ($used) {
                $this->skip($path, $prefix, $keyword, 'Assert has no rule for it');
            }
        }

        return $rules;
    }

    /**
     * @return list<Rule>
     */
    private function count(int $min, ?int $max, Ref $subject): array
    {
        $rules = [];

        if ($min > 0) {
            $rules[] = Assert::greaterThanOrEqual(Assert::count($subject), $min);
        }

        if ($max !== null) {
            $rules[] = Assert::lessThanOrEqual(Assert::count($subject), $max);
        }

        return $rules;
    }

    /**
     * @param list<int|string>                  $path
     * @param array<string, Closure(Ref): Rule> $known
     *
     * @return list<Rule>
     */
    private function format(?string $format, Ref $subject, array $path, string $prefix, array $known): array
    {
        if ($format === null || \in_array($format, self::ANNOTATIONS, true)) {
            return [];
        }

        if (isset($known[$format])) {
            return [$known[$format]($subject)];
        }

        $this->skip($path, $prefix, 'format', 'Assert has no rule for the format ' . $format);

        return [];
    }

    /**
     * anyOf, allOf, oneOf, not and if/then/else.
     *
     * @param list<int|string> $path
     *
     * @return list<Rule>
     */
    private function composition(AbstractSchema $schema, array $path, string $prefix): array
    {
        if (!$schema instanceof AbstractConditionSchema) {
            return [];
        }

        $subject = self::ref($path);
        $rules = [];

        foreach ($schema->allOf->items as $part) {
            $rules = [...$rules, ...$this->rules($part, $path, $prefix)];
        }

        foreach (['anyOf' => $schema->anyOf->items, 'oneOf' => $schema->oneOf->items] as $keyword => $alternatives) {
            if ($alternatives === []) {
                continue;
            }

            if ($keyword === 'oneOf') {
                $this->skip($path, $prefix, 'oneOf', 'checked as anyOf: that only one alternative holds is not');
            }

            $rules[] = Assert::any(...array_map(
                fn(AbstractSchema $alternative): Rule => self::combine($this->rules($alternative, $path, $prefix)) ?? self::anything($subject),
                $alternatives,
            ));
        }

        // a part left out of "not" or of a condition would turn the rule around: then the whole of it is left out
        if ($schema->not !== null && ($not = $this->whole($schema->not, $path, $prefix, 'not')) !== null) {
            $rules[] = Assert::not($not);
        }

        if ($schema->if !== null && ($schema->then !== null || $schema->else !== null)
            && ($condition = $this->whole($schema->if, $path, $prefix, 'if')) !== null) {
            $rules[] = Assert::when(
                $condition,
                self::combine($schema->then === null ? [] : $this->rules($schema->then, $path, $prefix)) ?? self::anything($subject),
                $schema->else === null ? null : self::combine($this->rules($schema->else, $path, $prefix)),
            );
        }

        return $rules;
    }

    /**
     * The rule of a schema said whole, or null when a part of it stayed out.
     *
     * @param list<int|string> $path
     */
    private function whole(AbstractSchema $schema, array $path, string $prefix, string $keyword): ?Rule
    {
        $before = \count($this->unexpressed);
        $rule = self::combine($this->rules($schema, $path, $prefix));

        if (\count($this->unexpressed) !== $before) {
            $this->skip($path, $prefix, $keyword, 'a part of it has no rule, and without that part it would check the opposite');

            return null;
        }

        return $rule ?? self::anything(self::ref($path));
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
