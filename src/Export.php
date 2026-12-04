<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\OpenApi\Components\Schemas\Abstract\AbstractSchema;

/**
 * The schema of a rule, and what of the rule the schema could not say.
 */
final readonly class Export
{
    /**
     * @param list<Unexpressed> $unexpressed
     */
    public function __construct(
        public AbstractSchema $schema,
        public array $unexpressed = [],
    ) {}
}
