<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use ReflectionFunctionAbstract;

/**
 * The summary and the description of an operation from the PHPDoc of its action: the first paragraph is the
 * summary, the paragraphs after it the description, up to the first tag.
 *     /**
 *      * Shows an order.
 *      *
 *      * Only the orders of the customer signed in.
 *      *
 *      * @throws NotFound
 *      *\/
 *
 * is the summary "Shows an order." and the description "Only the orders of the customer signed in.".
 */
final readonly class Docblock
{
    private function __construct(
        public ?string $summary,
        public ?string $description,
    ) {}

    public static function of(ReflectionFunctionAbstract $action): self
    {
        return self::parse($action->getDocComment());
    }

    public static function parse(false|string $comment): self
    {
        $lines = [];

        // a carriage return before a new line goes with the spaces at the end of a line
        foreach (explode("\n", $comment === false ? '' : $comment) as $line) {
            $line = rtrim((string) preg_replace('{^\s*(?:/\*\*|\*/|\*(?!/))?\s?|\s*\*/\s*$}', '', $line));

            if (str_starts_with(ltrim($line), '@')) {
                break;
            }

            $lines[] = $line;
        }

        $paragraphs = array_values(array_filter(
            array_map(trim(...), explode("\n\n", implode("\n", $lines))),
            static fn(string $paragraph): bool => $paragraph !== '',
        ));

        return new self(
            isset($paragraphs[0]) ? implode(' ', array_map(trim(...), explode("\n", $paragraphs[0]))) : null,
            \count($paragraphs) > 1 ? implode("\n\n", \array_slice($paragraphs, 1)) : null,
        );
    }
}
