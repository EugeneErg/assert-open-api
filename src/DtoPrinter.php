<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\Assert\Attributes\KeyCase;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractConditionSchema;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractEnumSchema;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractValues;
use EugeneErg\OpenApi\Components\Schemas\Abstract\DeferredSchema;
use EugeneErg\OpenApi\Components\Schemas\Array\Schema as ArraySchema;
use EugeneErg\OpenApi\Components\Schemas\Boolean\EnumSchema as BooleanEnum;
use EugeneErg\OpenApi\Components\Schemas\Boolean\Schema as BooleanSchema;
use EugeneErg\OpenApi\Components\Schemas\Integer\EnumSchema as IntegerEnum;
use EugeneErg\OpenApi\Components\Schemas\Integer\Schema as IntegerSchema;
use EugeneErg\OpenApi\Components\Schemas\Null\Schema as NullSchema;
use EugeneErg\OpenApi\Components\Schemas\Number\EnumSchema as NumberEnum;
use EugeneErg\OpenApi\Components\Schemas\Number\Schema as NumberSchema;
use EugeneErg\OpenApi\Components\Schemas\Object\Schema as ObjectSchema;
use EugeneErg\OpenApi\Components\Schemas\String\EnumSchema as StringEnum;
use EugeneErg\OpenApi\Components\Schemas\String\Schema as StringSchema;
use EugeneErg\OpenApi\Components\Schemas\Untyped\Schema as UntypedSchema;
use InvalidArgumentException;

/**
 * Writes schemas as classes of PHP with the attributes of eugene-erg/assert: a class per object, an enum per enum
 * of strings. Assert::attributes(Order::class) then checks what the schema describes.
 *
 *     foreach ((new DtoPrinter())->print($openapi->components->schemas->items, 'App\Dto') as $class => $code) {
 *         file_put_contents("src/Dto/{$class}.php", $code);
 *     }
 *
 * What a class cannot say of its schema is listed in its comment.
 */
final class DtoPrinter
{
    /** formats and the attributes that check them */
    private const array FORMATS = [
        'email' => 'Email', 'idn-email' => 'Email(true)', 'uuid' => 'Uuid', 'date' => 'Date', 'date-time' => 'DateTime',
        'time' => 'Time', 'duration' => 'Duration', 'ipv4' => 'Ip(4)', 'ipv6' => 'Ip(6)', 'hostname' => 'Hostname',
        'uri' => 'Uri', 'uri-reference' => 'UriReference', 'json-pointer' => 'JsonPointer', 'byte' => 'Base64',
        'int32' => 'Between(-2_147_483_648, 2_147_483_647)',
    ];

    /** formats that only describe a value: nothing checks them */
    private const array ANNOTATIONS = ['int64', 'float', 'double', 'binary', 'password'];

    /** @var array<int, string> the classes of schemas, by the object id of the schema */
    private array $names = [];

    /** @var array<string, string> the code of each class written, by name */
    private array $written = [];

    /** @var array<string, array<string, string>> the cases of each enum written, by its name */
    private array $enums = [];

    /** @var list<array{string, AbstractSchema}> the classes still to write: a name and its schema */
    private array $queue = [];

    private string $namespace = '';

    /** the class being written */
    private string $current = '';

    /**
     * @param array<array-key, AbstractSchema> $schemas   the schemas by name, as in components.schemas
     * @param string                           $namespace the namespace of the classes
     *
     * @return array<string, string> the code of each class, by its short name
     *
     * @throws InvalidArgumentException when the namespace is not one PHP takes
     */
    public function print(array $schemas, string $namespace): array
    {
        if ($namespace !== '' && preg_match('/^(?:[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*\\\)*[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*$/', $namespace) !== 1) {
            throw new InvalidArgumentException(\sprintf('"%s" is not a namespace.', $namespace));
        }

        $this->namespace = $namespace;
        $this->names = $this->written = $this->enums = $this->queue = [];

        // the classes of the components first: a property refers to them by name
        foreach ($schemas as $name => $schema) {
            $schema = self::resolve($schema);

            if (self::isClass($schema)) {
                $this->register($this->name((string) $name), $schema);
            }
        }

        while (($next = array_shift($this->queue)) !== null) {
            [$name, $schema] = $next;
            $this->written[$name] = $schema instanceof StringEnum ? $this->enum($name, $schema) : $this->class($name, $schema);
        }

        return $this->written;
    }

    /**
     * A schema that is a class of its own: an object, or an enum of strings each of which can name a case.
     */
    private static function isClass(AbstractSchema $schema): bool
    {
        return $schema instanceof ObjectSchema || ($schema instanceof StringEnum && self::cases($schema) !== null);
    }

    /**
     * A class to write for a schema.
     */
    private function register(string $name, AbstractSchema $schema): string
    {
        $this->names[spl_object_id($schema)] = $name;
        $this->queue[] = [$name, $schema];

        if ($schema instanceof StringEnum) {
            $this->enums[$name] = self::cases($schema) ?? [];
        }

        return $name;
    }

    private function class(string $name, AbstractSchema $schema): string
    {
        $this->current = $name;
        $notes = [];
        $parameters = [];

        $case = null;
        // a key of patternProperties is allowed too, and no attribute tells which
        $closed = $schema instanceof ObjectSchema && $schema->additionalProperties === false && $schema->patternProperties->items === [];

        if ($schema instanceof ObjectSchema) {
            $entries = [];

            foreach ($schema->properties->items as $key => $property) {
                $entries[] = [(string) $key, self::property((string) $key, array_column($entries, 1)), $property];
            }

            $case = self::case($entries);

            foreach ($entries as [$key, $property, $item]) {
                $parameters[] = $this->parameter($name, $key, $property, $case === null && $property !== $key, $item->schema, $item->required, $notes);
            }

            foreach ([
                'additionalProperties' => $schema->additionalProperties !== true && !$closed,
                'patternProperties' => $schema->patternProperties->items !== [],
                'propertyNames' => $schema->propertyNames !== null,
                'dependentRequired' => $schema->dependentRequired->items !== [],
                'dependentSchemas' => $schema->dependentSchemas->items !== [],
                'unevaluatedProperties' => $schema->unevaluatedProperties !== null,
                'minProperties' => $schema->minProperties > 0,
                'maxProperties' => $schema->maxProperties !== null,
            ] as $keyword => $used) {
                if ($used) {
                    $notes[] = "{$keyword}: no attribute says it";
                }
            }

            $notes = [...$notes, ...self::composition($schema, '')];
        }

        // a parameter with a default goes after those without: PHP wants it so
        usort($parameters, static fn(array $a, array $b): int => ($a['default'] !== null) <=> ($b['default'] !== null));

        $doc = self::doc($schema->description ?? $schema->title, $notes, '');
        $body = implode(",\n", array_map(static fn(array $parameter): string => $parameter['code'], $parameters));
        // an attribute does not tell PHPStan what the elements of an array are: the comment does
        $params = '';
        $types = array_filter(array_column($parameters, 'param', 'name'), static fn(?string $type): bool => $type !== null);

        if ($types !== []) {
            $width = max(array_map(strlen(...), $types));

            foreach ($types as $key => $type) {
                // aligned, as php-cs-fixer aligns them
                $params .= '     * @param ' . str_pad($type, $width) . " \${$key}\n";
            }

            $params = "    /**\n{$params}     */\n";
        }

        $arguments = [...($case === null ? [] : ["A\\KeyCase::{$case->name}"]), ...($closed ? ['extra: false'] : [])];
        $keys = $arguments === [] ? '' : '#[A\Keys(' . implode(', ', $arguments) . ")]\n";

        return $this->file(
            $doc . $keys . "final readonly class {$name}\n{\n"
            . ($parameters === [] ? '' : "{$params}    public function __construct(\n{$body},\n    ) {}\n")
            . "}\n",
            $keys !== '' || str_contains($body, '#[A\\'),
        );
    }

    /**
     * @param list<string> $notes what the class cannot say, added to
     * @param string       $name  the name of the property, of the key
     * @param bool         $from  the key is written apart: #[From]
     *
     * @return array{code: string, default: ?string, name: string, param: ?string} the param: the type of an array
     *                                                                             for the comment
     */
    private function parameter(string $class, string $key, string $name, bool $from, AbstractSchema $schema, bool $required, array &$notes): array
    {
        $described = $this->describe($schema, $class . ucfirst($name), $key, $notes);
        $default = null;

        if ($schema->default !== null) {
            $default = self::value($schema->default->value);

            if (!\in_array($described['type'], ['string', 'int', 'float', 'bool', 'array', 'mixed'], true)) {
                // a default of a class is a case of an enum, or nothing PHP can write
                $case = array_search($schema->default->value, $this->enums[$described['type']] ?? [], true);
                $default = \is_string($case) ? "{$described['type']}::{$case}" : null;

                if ($default === null) {
                    $notes[] = "{$key}, default: no class can have it";
                }
            }
        }

        if ($default === null && !$required) {
            // a key that may be missing is null when it is
            $described['nullable'] = true;
            $default = 'null';
        }

        $type = $described['type'] === 'mixed' ? 'mixed' : ($described['nullable'] ? '?' : '') . $described['type'];
        $code = self::doc($schema->description, [], '        ');

        foreach ([...($from ? ['From(' . self::value($key) . ')'] : []), ...$described['attributes']] as $attribute) {
            $code .= "        #[A\\{$attribute}]\n";
        }

        $param = $described['element'] === null ? null : ($described['nullable'] ? 'null|' : '') . "array<{$described['element']}>";

        return ['code' => $code . "        public {$type} \${$name}" . ($default === null ? '' : " = {$default}"), 'default' => $default, 'name' => $name, 'param' => $param];
    }

    /**
     * The type of a value and its attributes.
     *
     * @param string       $class the name of a class for an object or an enum written in place
     * @param list<string> $notes what the class cannot say, added to
     *
     * @return array{type: string, nullable: bool, attributes: list<string>, element: ?string} the element: the type
     *                                                                                         of the elements of an array, for its comment
     */
    private function describe(AbstractSchema $schema, string $class, string $path, array &$notes): array
    {
        $schema = self::resolve($schema);
        $nullable = $schema->nullable;

        // allOf of one schema is that schema; anyOf of a schema and null is that schema or null
        if ($schema instanceof UntypedSchema) {
            $parts = $schema->allOf->items !== [] ? $schema->allOf->items : $schema->anyOf->items;
            $others = array_values(array_filter($parts, static fn(AbstractSchema $part): bool => !$part instanceof NullSchema));

            if (\count($others) === 1 && ($schema->allOf->items === [] || \count($schema->allOf->items) === 1)) {
                $inner = $this->describe($others[0], $class, $path, $notes);
                $inner['nullable'] = $inner['nullable'] || $nullable || \count($others) < \count($parts);

                return $inner;
            }
        }

        $name = $this->names[spl_object_id($schema)] ?? null;

        if ($name === null && self::isClass($schema)) {
            $name = $this->register($this->name($class), $schema);
        }

        if ($name !== null) {
            return ['type' => $name, 'nullable' => $nullable, 'attributes' => [], 'element' => null];
        }

        $attributes = [];
        $element = null;
        $type = match (true) {
            $schema instanceof BooleanEnum => 'bool',
            $schema instanceof StringEnum => 'string',
            $schema instanceof IntegerEnum => 'int',
            $schema instanceof NumberEnum => 'float',
            $schema instanceof StringSchema => 'string',
            $schema instanceof IntegerSchema => 'int',
            $schema instanceof NumberSchema => 'float',
            $schema instanceof BooleanSchema => 'bool',
            $schema instanceof ArraySchema => 'array',
            default => 'mixed',
        };

        if ($schema instanceof BooleanEnum) {
            $attributes[] = 'Equal(' . self::value($schema->value) . ')';
        } elseif ($schema instanceof AbstractEnumSchema) {
            $attributes[] = 'In(' . self::value($schema->enums) . ')';
        } elseif ($schema instanceof StringSchema) {
            $attributes = $this->string($schema, $path, $notes);
        } elseif ($schema instanceof IntegerSchema || $schema instanceof NumberSchema) {
            $attributes = $this->number($schema, $path, $notes);
        } elseif ($schema instanceof ArraySchema) {
            $attributes = $this->array($schema, $class, $path, $notes, $element);
        }

        if (!$schema instanceof ObjectSchema) {
            $notes = [...$notes, ...self::composition($schema, $path)];
        }

        return ['type' => $type, 'nullable' => $nullable, 'attributes' => $attributes, 'element' => $element];
    }

    /**
     * @param list<string> $notes
     *
     * @return list<string>
     */
    private function string(StringSchema $schema, string $path, array &$notes): array
    {
        $attributes = [];

        if ($schema->minLength > 0 || $schema->maxLength !== null) {
            $attributes[] = 'Length(' . self::bounds($schema->minLength, $schema->maxLength) . ')';
        }

        if ($schema->pattern !== null) {
            $pcre = PcrePattern::of($schema->pattern);

            if (\is_string($pcre)) {
                $notes[] = "{$path}, pattern: {$pcre}";
            } else {
                $attributes[] = 'Regex(' . self::value($pcre->pattern) . ')';
            }
        }

        return [...$attributes, ...$this->format($schema->format, $path, $notes)];
    }

    /**
     * @param list<string> $notes
     *
     * @return list<string>
     */
    private function number(IntegerSchema|NumberSchema $schema, string $path, array &$notes): array
    {
        $attributes = [];

        if ($schema->minimum !== null) {
            $attributes[] = ($schema->exclusiveMinimum ? 'GreaterThan(' : 'GreaterThanOrEqual(') . self::value($schema->minimum) . ')';
        }

        if ($schema->maximum !== null) {
            $attributes[] = ($schema->exclusiveMaximum ? 'LessThan(' : 'LessThanOrEqual(') . self::value($schema->maximum) . ')';
        }

        if ($schema->multipleOf !== null) {
            $attributes[] = 'MultipleOf(' . self::value($schema->multipleOf) . ')';
        }

        return [...$attributes, ...$this->format($schema->format, $path, $notes)];
    }

    /**
     * @param list<string> $notes
     * @param ?string      $element the type of the elements, set
     *
     * @param-out string $element
     *
     * @return list<string>
     */
    private function array(ArraySchema $schema, string $class, string $path, array &$notes, ?string &$element): array
    {
        $attributes = [];

        if ($schema->minItems > 0 || $schema->maxItems !== null) {
            $attributes[] = 'Count(' . self::bounds($schema->minItems, $schema->maxItems) . ')';
        }

        if ($schema->uniqueItems) {
            $attributes[] = 'Unique';
        }

        $element = 'mixed';

        if ($schema->items !== null) {
            $items = $this->describe($schema->items, $class . 'Item', $path . '.*', $notes);
            $element = match (true) {
                $items['type'] === 'mixed' => 'mixed',
                $items['element'] !== null => "array<{$items['element']}>",
                default => ($items['nullable'] ? 'null|' : '') . ($items['type'] === 'float' ? 'int|float' : $items['type']),
            };
            $each = $this->each($items);

            if ($each !== null) {
                $attributes[] = $each;
            }
        }

        foreach ([
            'contains' => $schema->contains !== null,
            'prefixItems' => $schema->prefixItems->items !== [],
            'minContains' => $schema->minContains !== null,
            'maxContains' => $schema->maxContains !== null,
            'unevaluatedItems' => $schema->unevaluatedItems !== null,
        ] as $keyword => $used) {
            if ($used) {
                $notes[] = "{$path}, {$keyword}: no attribute says it";
            }
        }

        return $attributes;
    }

    /**
     * Each of the elements: by its class, or by its type and attributes.
     *
     * @param array{type: string, nullable: bool, attributes: list<string>, element: ?string} $items
     */
    private function each(array $items): ?string
    {
        if (\in_array($items['type'], ['string', 'int', 'float', 'bool', 'array', 'mixed'], true)) {
            $type = $items['type'] === 'float' ? 'int|float' : $items['type'];
            $rules = $type === 'mixed' ? [] : ["new A\\Type('" . ($items['nullable'] ? $type . '|null' : $type) . "')"];

            foreach ($items['attributes'] as $attribute) {
                $rules[] = 'new A\\' . (str_contains($attribute, '(') ? $attribute : $attribute . '()');
            }

            return $rules === [] ? null : 'Each(' . implode(', ', $rules) . ')';
        }

        return 'Each(' . ($items['type'] === $this->current ? 'self' : $items['type']) . '::class)';
    }

    /**
     * @param list<string> $notes
     *
     * @return list<string>
     */
    private function format(?string $format, string $path, array &$notes): array
    {
        if ($format === null || \in_array($format, self::ANNOTATIONS, true)) {
            return [];
        }

        if (isset(self::FORMATS[$format])) {
            return [self::FORMATS[$format]];
        }

        $notes[] = "{$path}, format: no attribute for the format {$format}";

        return [];
    }

    /**
     * The name of a property of a key: its words in camel case, "user_name" is userName, "x-ray" xRay, "2fa"
     * value2fa; a name taken already gets a number.
     *
     * @param list<string> $taken
     */
    private static function property(string $key, array $taken): string
    {
        preg_match_all('/[\p{L}\p{N}]+/u', $key, $words);
        $first = array_shift($words[0]) ?? '';
        $name = lcfirst($first) . implode('', array_map(ucfirst(...), $words[0]));
        // a word of letters and digits: no name only when it is none, or starts with a digit
        $name = $name === '' || preg_match('/^\d/', $name) === 1 ? 'value' . $name : $name;
        $unique = $name;

        for ($number = 2; \in_array($unique, $taken, true); ++$number) {
            $unique = $name . $number;
        }

        return $unique;
    }

    /**
     * The case all the keys are written in, when one is and some key is not its name: #[Keys] then says it once.
     *
     * @param list<array{string, string, mixed}> $entries the keys and their names
     */
    private static function case(array $entries): ?KeyCase
    {
        foreach ([KeyCase::Snake, KeyCase::Kebab, KeyCase::Pascal] as $case) {
            $all = $entries !== [];
            $renamed = false;

            foreach ($entries as [$key, $name]) {
                $all = $all && $case->of($name) === $key;
                $renamed = $renamed || $name !== $key;
            }

            if ($all && $renamed) {
                return $case;
            }
        }

        return null;
    }

    /**
     * What of allOf, anyOf, oneOf, not and if/then/else the class cannot say.
     *
     * @return list<string>
     */
    private static function composition(AbstractSchema $schema, string $path): array
    {
        if (!$schema instanceof AbstractConditionSchema) {
            return [];
        }

        $notes = [];
        $prefix = $path === '' ? '' : $path . ', ';

        foreach ([
            'allOf' => $schema->allOf->items !== [],
            'anyOf' => $schema->anyOf->items !== [],
            'oneOf' => $schema->oneOf->items !== [],
            'not' => $schema->not !== null,
            'if' => $schema->if !== null,
        ] as $keyword => $used) {
            if ($used) {
                $notes[] = "{$prefix}{$keyword}: no attribute says it";
            }
        }

        return $notes;
    }

    private function enum(string $name, StringEnum $schema): string
    {
        $cases = '';

        foreach (self::cases($schema) ?? [] as $case => $value) {
            $cases .= "    case {$case} = " . self::value($value) . ";\n";
        }

        return $this->file(self::doc($schema->description ?? $schema->title, [], '') . "enum {$name}: string\n{\n{$cases}}\n", false);
    }

    /**
     * The cases of an enum of strings by name: "in-progress" is InProgress; null when two values give one name.
     *
     * @return null|array<string, string>
     */
    private static function cases(StringEnum $schema): ?array
    {
        $cases = [];

        foreach ($schema->enums->items as $value) {
            if (!\is_string($value)) {
                return null;
            }

            preg_match_all('/[a-zA-Z0-9]+/', $value, $words);
            $case = implode('', array_map(static fn(string $word): string => ucfirst(strtolower($word)), $words[0]));
            $case = preg_match('/^[a-zA-Z]/', $case) === 1 ? $case : 'Value' . $case;

            if (isset($cases[$case]) || $case === 'Value' || strtolower($case) === 'class') {
                return null;
            }

            $cases[$case] = $value;
        }

        return $cases === [] ? null : $cases;
    }

    private function file(string $code, bool $attributes): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\n"
            . ($this->namespace === '' ? '' : "namespace {$this->namespace};\n\n")
            . ($attributes ? "use EugeneErg\\Assert\\Attributes as A;\n\n" : '')
            . $code;
    }

    /**
     * A name of a class for a schema: user_address and User-Address are UserAddress, 2fa is Schema2fa; unique.
     */
    private function name(string $schema): string
    {
        preg_match_all('/[a-zA-Z0-9]+/', $schema, $words);
        $name = implode('', array_map(ucfirst(...), $words[0]));
        $name = preg_match('/^[a-zA-Z]/', $name) === 1 ? $name : 'Schema' . $name;
        $taken = array_map(strtolower(...), $this->names);
        $unique = $name;

        for ($number = 2; \in_array(strtolower($unique), $taken, true); ++$number) {
            $unique = $name . $number;
        }

        return $unique;
    }

    /**
     * @param list<string> $notes
     */
    private static function doc(?string $text, array $notes, string $indent): string
    {
        $lines = $text === null || $text === '' ? [] : explode("\n", $text);

        if ($notes !== []) {
            $lines = [...$lines, ...($lines === [] ? [] : ['']), 'Not checked:', ...array_map(static fn(string $note): string => '- ' . $note, $notes)];
        }

        if ($lines === []) {
            return '';
        }

        return "{$indent}/**\n" . implode('', array_map(
            static fn(string $line): string => $indent . rtrim(' * ' . str_replace('*/', '* /', $line)) . "\n",
            $lines,
        )) . "{$indent} */\n";
    }

    private static function bounds(int $min, ?int $max): string
    {
        return match (true) {
            $max === null => "min: {$min}",
            $min === 0 => "max: {$max}",
            default => "{$min}, {$max}",
        };
    }

    private static function resolve(AbstractSchema $schema): AbstractSchema
    {
        return $schema instanceof DeferredSchema ? $schema->resolve() : $schema;
    }

    /**
     * A value as PHP code, arrays written short.
     */
    private static function value(mixed $value): string
    {
        if ($value instanceof AbstractValues) {
            $value = $value->items;
        }

        if (\is_string($value)) {
            // a backslash doubled only where it has to be, as the code style of the project writes it: '\d', not '\\d'
            return "'" . preg_replace('/\\\(?=[\\\\\']|$)|\'/', '\\\$0', $value) . "'";
        }

        if (!\is_array($value)) {
            // lower case, as PSR-12 wants it
            return $value === null ? 'null' : var_export($value, true);
        }

        $items = [];

        foreach ($value as $key => $item) {
            $items[] = (array_is_list($value) ? '' : var_export($key, true) . ' => ') . self::value($item);
        }

        return '[' . implode(', ', $items) . ']';
    }
}
