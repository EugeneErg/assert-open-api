<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use Attribute;
use InvalidArgumentException;

/**
 * The name of the schema of a class in components.schemas, when its short name is not the one: two classes
 * named Order in two namespaces, or a name the clients already know.
 */
#[Attribute(Attribute::TARGET_CLASS)]
final readonly class SchemaName
{
    public function __construct(public string $name)
    {
        if (preg_match('/^[a-zA-Z0-9._-]+$/', $name) !== 1) {
            throw new InvalidArgumentException(\sprintf(
                'The schema name "%s" is not a name of components: letters, digits, ".", "_" and "-".',
                $name,
            ));
        }
    }
}
