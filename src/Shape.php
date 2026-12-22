<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractValues;
use EugeneErg\RegularExpression\RegularExpression;

/**
 * What the rules say about one value, collected before it becomes a schema.
 *
 * @internal
 */
final class Shape
{
    /** @var null|list<string> JSON types the value may have; null when no rule says */
    public ?array $types = null;

    public bool $nullable = false;

    /** what the PHPDoc of the field says of the value */
    public ?string $description = null;

    /** the default of the field; null when it has none the document says */
    public AbstractValues|bool|float|int|string|null $default = null;

    /** whether the value must not be empty: a string, an array or an object alike */
    public bool $nonEmpty = false;

    public ?int $minLength = null;

    public ?int $maxLength = null;

    public ?string $pattern = null;

    /** the pattern as PHP wrote it, for an example of it */
    public ?RegularExpression $source = null;

    public ?string $format = null;

    /** @var null|class-string the class whose attributes describe the value: its schema stands here */
    public ?string $class = null;

    /** a file: a string of bytes, as multipart/form-data sends it */
    public bool $file = false;

    public float|int|null $multipleOf = null;

    public bool $uniqueItems = false;

    public float|int|null $minimum = null;

    public float|int|null $maximum = null;

    public bool $exclusiveMinimum = false;

    public bool $exclusiveMaximum = false;

    /** bounds of the number of elements or properties */
    public ?int $minCount = null;

    public ?int $maxCount = null;

    /** @var null|list<null|bool|float|int|string> */
    public ?array $enum = null;

    /** @var array<string, self> */
    public array $properties = [];

    /** @var list<string> */
    public array $required = [];

    public bool $additionalProperties = true;

    public ?self $items = null;

    public ?self $contains = null;

    /** the keys of an object; its elements, when it has them, are then the values of the keys */
    public ?self $propertyNames = null;

    /** @var list<self> */
    public array $anyOf = [];

    /** @var list<self> parts that must all hold, when a slot above is already taken */
    public array $allOf = [];

    public ?self $not = null;

    public ?self $if = null;

    public ?self $then = null;

    public ?self $else = null;

    /**
     * The node of a key of this object, created when missing.
     */
    public function property(string $key): self
    {
        return $this->properties[$key] ??= new self();
    }

    /**
     * Keeps only the types both this shape and the rule allow.
     *
     * @param list<string> $types
     */
    public function restrictTypes(array $types): void
    {
        $kept = [];

        foreach ($this->types ?? $types as $type) {
            foreach ($types as $allowed) {
                // an integer is a number: number and integer leave integer
                $common = match (true) {
                    $type === $allowed => $type,
                    $type === 'integer' && $allowed === 'number', $type === 'number' && $allowed === 'integer' => 'integer',
                    default => null,
                };

                if ($common !== null && !\in_array($common, $kept, true)) {
                    $kept[] = $common;
                }
            }
        }

        $this->types = $kept;
    }

    /**
     * This shape when its composition slot is free, otherwise a new part of it.
     */
    public function free(bool $taken): self
    {
        if (!$taken) {
            return $this;
        }

        $part = new self();
        $this->allOf[] = $part;

        return $part;
    }

    public function require(string $key): void
    {
        if (!\in_array($key, $this->required, true)) {
            $this->required[] = $key;
        }
    }
}
