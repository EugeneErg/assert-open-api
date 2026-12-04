<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

/**
 * A rule, or a part of one, that the schema could not say: a comparison with another field,
 * a callback, a class. Validation still checks it; the documentation does not show it.
 */
final readonly class Unexpressed
{
    /**
     * @param string $path   where the rule looks, as in messages: "items.*.qty"; empty for the value itself
     * @param string $rule   the code of the rule, e.g. "lessThanOrEqual"
     * @param string $reason why the schema cannot say it
     */
    public function __construct(
        public string $path,
        public string $rule,
        public string $reason,
    ) {}
}
