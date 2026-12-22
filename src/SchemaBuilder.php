<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Components\Schemas\Abstract\DeferredSchema;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchemas;
use EugeneErg\OpenApi\Components\Schemas\Array\Schema as ArraySchema;
use EugeneErg\OpenApi\Components\Schemas\Boolean\EnumSchema as BooleanEnum;
use EugeneErg\OpenApi\Components\Schemas\Boolean\Schema as BooleanSchema;
use EugeneErg\OpenApi\Components\Schemas\Integer\EnumSchema as IntegerEnum;
use EugeneErg\OpenApi\Components\Schemas\Integer\Integers;
use EugeneErg\OpenApi\Components\Schemas\Integer\Schema as IntegerSchema;
use EugeneErg\OpenApi\Components\Schemas\Null\Schema as NullSchema;
use EugeneErg\OpenApi\Components\Schemas\Number\EnumSchema as NumberEnum;
use EugeneErg\OpenApi\Components\Schemas\Number\Numbers;
use EugeneErg\OpenApi\Components\Schemas\Number\Schema as NumberSchema;
use EugeneErg\OpenApi\Components\Schemas\Object\Properties;
use EugeneErg\OpenApi\Components\Schemas\Object\Property;
use EugeneErg\OpenApi\Components\Schemas\Object\Schema as ObjectSchema;
use EugeneErg\OpenApi\Components\Schemas\String\EnumSchema as StringEnum;
use EugeneErg\OpenApi\Components\Schemas\String\Schema as StringSchema;
use EugeneErg\OpenApi\Components\Schemas\String\Strings;
use EugeneErg\OpenApi\Components\Schemas\String\Value as StringValue;
use EugeneErg\OpenApi\Components\Schemas\Integer\Value as IntegerValue;
use EugeneErg\OpenApi\Components\Schemas\Number\Value as NumberValue;
use EugeneErg\OpenApi\Components\Schemas\Boolean\Value as BooleanValue;
use EugeneErg\OpenApi\Components\Schemas\Array\Value as ArrayValue;
use EugeneErg\OpenApi\Components\Schemas\Array\OpenapiArray;
use EugeneErg\OpenApi\Components\Schemas\Object\Value as ObjectValue;
use EugeneErg\OpenApi\Components\Schemas\Object\OpenapiObject;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Value as UntypedValue;
use EugeneErg\RegularExpression\Generation\StringGenerator;
use EugeneErg\RegularExpression\RegularExpressionException;
use EugeneErg\OpenApi\Components\Schemas\Untyped\EnumSchema as UntypedEnum;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schema as UntypedSchema;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schemas;
use EugeneErg\OpenApi\Version;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Values;

/**
 * Turns a shape into a schema of eugene-erg/open-api.
 *
 * @internal
 */
final class SchemaBuilder
{
    /** @var array<class-string, AbstractSchema> the schemas of the classes built so far */
    public array $classes = [];

    /** @var array<class-string, int> how many times each class was asked for, by the registry and by the shapes */
    public array $uses = [];

    /** @var array<class-string, bool> the classes being built: one met inside itself is a reference */
    private array $building = [];

    /**
     * @param array<class-string, Shape> $shapes the classes the rule refers to
     */
    public function __construct(
        private readonly array $shapes,
        /** the version the schemas are for: a file is `format: binary` before 3.1, `contentMediaType` from it */
        private readonly Version $version,
        /** an example of each pattern, by eugene-erg/regular-expression: off unless the author asks for it */
        private readonly bool $examples,
    ) {}

    public function build(Shape $shape): AbstractSchema
    {
        if ($shape->class !== null) {
            $schema = $this->schemaOf($shape->class);

            // a reference has no siblings in OpenAPI 3.0: the flag and the description go on a schema around it
            return $shape->nullable || $shape->description !== null
                ? new UntypedSchema(description: $shape->description, nullable: $shape->nullable, allOf: new Schemas($schema))
                : $schema;
        }

        $types = self::types($shape);

        if ($shape->enum !== null) {
            return $this->composed($this->enum($shape, $types), $shape);
        }

        if ($types === null) {
            return $this->composed(null, $shape);
        }

        // null is no JSON type of its own in OpenAPI 3.0: it is a flag on the others
        $nullable = $shape->nullable || \in_array('null', $types, true);
        $types = array_values(array_diff($types, ['null']));

        return match (\count($types)) {
            0 => $nullable ? $this->composed(new NullSchema(description: self::inner($shape)), $shape) : self::never(),
            1 => $this->typed($types[0], $shape, $nullable, true),
            // several types: each alternative keeps the constraints of its own type
            default => $this->composed(null, $shape, new Schemas(...array_map(fn(string $type): AbstractSchema => $this->typed($type, $shape, $nullable, false), $types))),
        };
    }

    /**
     * The JSON types of the value: as the rules say, or as its elements and keys show.
     *
     * @return null|array<string>
     */
    private static function types(Shape $shape): ?array
    {
        // keys checked: an object, its elements the values of the keys
        $asArray = $shape->propertyNames === null && ($shape->items !== null || $shape->contains !== null);
        $asObject = $shape->properties !== [] || !$shape->additionalProperties || $shape->propertyNames !== null;
        $types = $shape->types ?? array_keys(array_filter([
            'array' => $asArray || (!$asObject && ($shape->minCount !== null || $shape->maxCount !== null)),
            'object' => $asObject,
        ]));

        if ($shape->types === null && $types === []) {
            return null;
        }

        // a PHP array is a JSON array or object: what the rules say about it decides which
        if ($asArray !== $asObject && \in_array('array', $types, true) && \in_array('object', $types, true)) {
            return array_diff($types, [$asArray ? 'object' : 'array']);
        }

        return $types;
    }

    private function typed(string $type, Shape $shape, bool $nullable, bool $composed): AbstractSchema
    {
        $length = self::range($shape->minLength, $shape->maxLength, $shape->nonEmpty);
        $count = self::range($shape->minCount, $shape->maxCount, $shape->nonEmpty);
        $anyOf = $composed ? $this->alternatives($shape) : null;
        $allOf = $composed ? $this->parts($shape, null) : null;
        $not = $composed && $shape->not !== null ? $this->build($shape->not) : null;
        $if = $composed && $shape->if !== null ? $this->build($shape->if) : null;
        $then = $composed && $shape->then !== null ? $this->build($shape->then) : null;
        $else = $composed && $shape->else !== null ? $this->build($shape->else) : null;

        $example = $length === null ? null : $this->example($shape, $length);

        // of several types, the schema around the alternatives has the description
        $description = $composed ? $shape->description : null;
        $default = $composed ? $shape->default : null;

        return match ($type) {
            'string' => $length === null ? self::never() : new StringSchema(
                description: $description,
                nullable: $nullable,
                default: \is_string($default) ? new StringValue($default) : null,
                anyOf: $anyOf,
                allOf: $allOf,
                not: $not,
                minLength: $length[0],
                maxLength: $length[1],
                pattern: $shape->pattern,
                example: $this->version->isV31() ? null : self::value($example),
                examples: $this->version->isV31() ? self::values($example) : null,
                format: $shape->file && !$this->version->isV31() ? 'binary' : $shape->format,
                contentMediaType: $shape->file && $this->version->isV31() ? 'application/octet-stream' : null,
                if: $if,
                then: $then,
                else: $else,
            ),
            'integer' => new IntegerSchema(
                description: $description,
                nullable: $nullable,
                default: \is_int($default) ? new IntegerValue($default) : null,
                anyOf: $anyOf,
                allOf: $allOf,
                not: $not,
                multipleOf: $shape->multipleOf,
                minimum: $shape->minimum,
                maximum: $shape->maximum,
                exclusiveMinimum: $shape->exclusiveMinimum,
                exclusiveMaximum: $shape->exclusiveMaximum,
                if: $if,
                then: $then,
                else: $else,
            ),
            'number' => new NumberSchema(
                description: $description,
                nullable: $nullable,
                default: \is_int($default) || \is_float($default) ? new NumberValue($default) : null,
                anyOf: $anyOf,
                allOf: $allOf,
                not: $not,
                multipleOf: $shape->multipleOf,
                minimum: $shape->minimum,
                maximum: $shape->maximum,
                exclusiveMinimum: $shape->exclusiveMinimum,
                exclusiveMaximum: $shape->exclusiveMaximum,
                if: $if,
                then: $then,
                else: $else,
            ),
            'boolean' => new BooleanSchema(description: $description, nullable: $nullable, default: \is_bool($default) ? new BooleanValue($default) : null, anyOf: $anyOf, allOf: $allOf, not: $not, if: $if, then: $then, else: $else),
            'array' => $count === null ? self::never() : new ArraySchema(
                items: $shape->items === null ? null : $this->build($shape->items),
                description: $description,
                nullable: $nullable,
                default: $default instanceof OpenapiArray ? new ArrayValue($default) : null,
                anyOf: $anyOf,
                allOf: $allOf,
                not: $not,
                minItems: $count[0],
                maxItems: $count[1],
                uniqueItems: $shape->uniqueItems,
                contains: $shape->contains === null ? null : $this->build($shape->contains),
                if: $if,
                then: $then,
                else: $else,
            ),
            default => $count === null ? self::never() : new ObjectSchema(
                properties: $this->properties($shape),
                description: $description,
                nullable: $nullable,
                default: self::map($default),
                anyOf: $anyOf,
                allOf: $allOf,
                not: $not,
                minProperties: $count[0],
                maxProperties: $count[1],
                propertyNames: $shape->propertyNames === null ? null : $this->build($shape->propertyNames),
                additionalProperties: $shape->additionalProperties && $shape->propertyNames !== null && $shape->items !== null ? $this->build($shape->items) : $shape->additionalProperties,
                if: $if,
                then: $then,
                else: $else,
            ),
        };
    }

    /**
     * The simplest string of the only pattern of a string, when nothing else of the shape could reject it.
     *
     * @param array{int, ?int} $length
     */
    private function example(Shape $shape, array $length): ?string
    {
        if (!$this->examples || $shape->source === null || $shape->format !== null || self::isComposed($shape)) {
            return null;
        }

        try {
            $example = (new StringGenerator())->simplest($shape->source);
        } catch (RegularExpressionException) {
            return null;
        }

        $size = mb_strlen($example);

        return $size >= $length[0] && ($length[1] === null || $size <= $length[1]) ? $example : null;
    }

    private static function isComposed(Shape $shape): bool
    {
        return $shape->allOf !== [] || $shape->anyOf !== [] || $shape->not !== null || $shape->if !== null;
    }

    /**
     * The description of the schema a composition is made around: its own when nothing else is composed with it, as
     * the schema then stands alone; else the composition has it.
     */
    private static function inner(Shape $shape): ?string
    {
        return self::isComposed($shape) ? null : $shape->description;
    }

    /**
     * The default of an object: an empty array of PHP is an empty list and an empty map alike.
     */
    private static function map(mixed $default): ?ObjectValue
    {
        if ($default instanceof OpenapiArray && $default->items === []) {
            return new ObjectValue(new OpenapiObject());
        }

        return $default instanceof OpenapiObject ? new ObjectValue($default) : null;
    }

    private static function value(?string $example): ?StringValue
    {
        return $example === null ? null : new StringValue($example);
    }

    private static function values(?string $example): ?Strings
    {
        return $example === null ? null : new Strings($example);
    }

    /**
     * The bounds of a length or a count; null when no length fits them: "less than 0", "at least 3 and at most 2".
     *
     * @return null|array{int<0, max>, null|int<0, max>}
     */
    private static function range(?int $min, ?int $max, bool $nonEmpty): ?array
    {
        $min ??= 0;

        if ($nonEmpty) {
            $min = max($min, 1);
        }

        if ($min < 0 || ($max !== null && $max < $min)) {
            return null;
        }

        return [$min, $max];
    }

    private function properties(Shape $shape): Properties
    {
        $properties = [];

        foreach ($shape->properties as $key => $property) {
            $properties[$key] = new Property($this->build($property), \in_array((string) $key, $shape->required, true));
        }

        return Properties::fromArray($properties);
    }

    /**
     * @param null|array<string> $types
     */
    private function enum(Shape $shape, ?array $types): AbstractSchema
    {
        $nullable = $shape->nullable;
        $values = $strings = $integers = $numbers = $booleans = [];

        foreach ($shape->enum ?? [] as $value) {
            if ($value === null) {
                $nullable = $nullable || $types === null || \in_array('null', $types, true);
            } elseif (($types === null || self::fits($value, $types)) && !\in_array($value, $values, true)) {
                $values[] = $value;
                match (true) {
                    \is_string($value) => $strings[] = $value,
                    \is_bool($value) => $booleans[] = $value,
                    default => $numbers[] = $value,
                };

                if (\is_int($value)) {
                    $integers[] = $value;
                }
            }
        }

        $description = self::inner($shape);
        // one the rules refuse is no value of the enum
        $default = !self::isComposed($shape) && \in_array($shape->default, $values, true) ? $shape->default : null;

        return match ($values) {
            [] => $nullable ? new NullSchema(description: $description) : self::never(),
            $strings => new StringEnum(new Strings(...$strings), description: $description, nullable: $nullable, default: \is_string($default) ? new StringValue($default) : null),
            $integers => new IntegerEnum(new Integers(...$integers), description: $description, nullable: $nullable, default: \is_int($default) ? new IntegerValue($default) : null),
            $numbers => new NumberEnum(new Numbers(...$numbers), description: $description, nullable: $nullable, default: \is_int($default) || \is_float($default) ? new NumberValue($default) : null),
            $booleans => \count($booleans) === 1 ? new BooleanEnum($booleans[0], description: $description, nullable: $nullable, default: \is_bool($default) ? new BooleanValue($default) : null) : new BooleanSchema(description: $description, nullable: $nullable, default: \is_bool($default) ? new BooleanValue($default) : null),
            default => new UntypedEnum(new Values(...$values), description: $description, nullable: $nullable, default: \is_scalar($default) ? new UntypedValue($default) : null),
        };
    }

    /**
     * @param array<string> $types
     */
    private static function fits(bool|float|int|string $value, array $types): bool
    {
        return match (true) {
            \is_string($value) => \in_array('string', $types, true),
            \is_bool($value) => \in_array('boolean', $types, true),
            \is_int($value) => \in_array('integer', $types, true) || \in_array('number', $types, true),
            default => \in_array('number', $types, true),
        };
    }

    /**
     * The given schema with the composition of the shape added; the composition alone when there is no schema.
     *
     * @param null|Schemas $types alternatives of several types, the schema then being null
     */
    private function composed(?AbstractSchema $schema, Shape $shape, ?Schemas $types = null): AbstractSchema
    {
        $alternatives = $this->alternatives($shape);

        // the alternatives of the types take anyOf: those of the rules go into a part
        [$anyOf, $schema] = $types === null
            ? [$alternatives, $schema]
            : [$types, $alternatives === null ? null : new UntypedSchema(anyOf: $alternatives)];

        $outer = $schema === null || self::isComposed($shape);

        return new UntypedSchema(
            description: $outer ? $shape->description : null,
            default: $outer && $shape->default !== null ? new UntypedValue($shape->default) : null,
            // a format of a shape without a type: one more format of a string, or an alternative of one
            format: $shape->types === null ? $shape->format : null,
            anyOf: $anyOf,
            allOf: $this->parts($shape, $schema),
            not: $shape->not === null ? null : $this->build($shape->not),
            if: $shape->if === null ? null : $this->build($shape->if),
            then: $shape->then === null ? null : $this->build($shape->then),
            else: $shape->else === null ? null : $this->build($shape->else),
        );
    }

    /**
     * The schema given, then the parts of the shape: all of them must hold.
     */
    private function parts(Shape $shape, ?AbstractSchema $schema): ?AbstractSchemas
    {
        $parts = array_map($this->build(...), $shape->allOf);

        if ($schema !== null) {
            array_unshift($parts, $schema);
        }

        return $parts === [] ? null : new Schemas(...$parts);
    }

    private function alternatives(Shape $shape): ?AbstractSchemas
    {
        return $shape->anyOf === [] ? null : new Schemas(...array_map($this->build(...), $shape->anyOf));
    }

    /**
     * A schema no value satisfies.
     */
    private static function never(): AbstractSchema
    {
        return new UntypedSchema(not: new UntypedSchema());
    }

    /**
     * The schema of a class, built once; inside itself, a deferred reference to it.
     *
     * @param class-string $class
     */
    private function schemaOf(string $class): AbstractSchema
    {
        $this->uses[$class] = ($this->uses[$class] ?? 0) + 1;

        if ($this->building[$class] ?? false) {
            // read once the class is built, which it is by then
            // @phpstan-ignore offsetAccess.notFound
            return new DeferredSchema(fn(): AbstractSchema => $this->classes[$class]);
        }

        if (!isset($this->classes[$class])) {
            $this->building[$class] = true;
            // the collector describes every class it marks
            // @phpstan-ignore offsetAccess.notFound
            $this->classes[$class] = $this->build($this->shapes[$class]);
            unset($this->building[$class]);
        }

        return $this->classes[$class];
    }
}
