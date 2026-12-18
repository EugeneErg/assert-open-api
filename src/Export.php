<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;

/**
 * The schema of a rule, the schemas of the classes it refers to, and what of the rule the schemas could not say.
 * Put the classes in components.schemas: the schema then refers to them by $ref, and a class that holds itself
 * needs it.
 */
final readonly class Export
{
    /**
     * @param list<Unexpressed>             $unexpressed
     * @param array<string, AbstractSchema> $components  the schemas of the classes, by their short names
     * @param list<Note>                    $notes       rules the schema says that are worth a second look
     */
    public function __construct(
        public AbstractSchema $schema,
        public array $unexpressed = [],
        public array $components = [],
        public array $notes = [],
    ) {}
}
