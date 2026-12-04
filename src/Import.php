<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\Assert\Rule;

/**
 * The rule of a schema, and what of the schema the rule could not say.
 */
final readonly class Import
{
    /**
     * @param list<Unexpressed> $unexpressed
     */
    public function __construct(
        public Rule $rule,
        public array $unexpressed = [],
    ) {}
}
