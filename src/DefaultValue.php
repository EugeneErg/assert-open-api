<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use BackedEnum;
use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractValues;
use EugeneErg\OpenApi\Components\Schemas\Array\OpenapiArray;
use EugeneErg\OpenApi\Components\Schemas\Object\OpenapiObject;

/**
 * The default of a field as JSON has it: a scalar, a case of an enum by its value, a list or a map of these.
 *
 * @internal
 */
final readonly class DefaultValue
{
    /**
     * Null when there is none to write: an object has no JSON of its own, and null is what `nullable` says already.
     */
    public static function of(mixed $value): AbstractValues|bool|float|int|string|null
    {
        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if (!\is_array($value)) {
            // an infinite number has no JSON
            return \is_scalar($value) && (!\is_float($value) || is_finite($value)) ? $value : null;
        }

        $items = [];

        foreach ($value as $key => $item) {
            $items[$key] = self::of($item);

            // half of a list would be another default
            if ($items[$key] === null && $item !== null) {
                return null;
            }
        }

        return array_is_list($items) ? OpenapiArray::fromArray($items) : OpenapiObject::fromArray($items);
    }
}
