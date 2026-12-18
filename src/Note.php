<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

/**
 * A rule the schema says, with something to look at: a pattern that may backtrack without end (ReDoS), or whose $
 * lets a final newline in. Unlike Unexpressed, the document is whole; the rule is worth a second look.
 */
final readonly class Note
{
    /**
     * @param string $path    where the rule looks, as in messages: "items.*.sku"; empty for the value itself
     * @param string $rule    the code of the rule, e.g. "regex"
     * @param string $message what to look at, and where in the pattern
     */
    public function __construct(
        public string $path,
        public string $rule,
        public string $message,
    ) {}
}
