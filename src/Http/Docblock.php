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

        foreach (self::lines($comment) as $line) {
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

    /**
     * What follows each tag of the name, its lines joined, up to a blank line or the next tag.
     *
     * @return list<string>
     *
     * @internal
     */
    public static function tags(false|string $comment, string $name): array
    {
        $tags = [];
        $prefix = '@' . $name . ' ';
        $open = false;

        foreach (self::lines($comment) as $line) {
            $line = trim($line);

            if (str_starts_with($line, '@') || $line === '') {
                $open = str_starts_with($line, $prefix);

                if ($open) {
                    $tags[] = ltrim(substr($line, \strlen($prefix)));
                }
            } elseif ($open) {
                $tags[] = array_pop($tags) . ' ' . $line;
            }
        }

        return $tags;
    }

    /**
     * The lines of a comment without its stars.
     *
     * @return list<string>
     */
    private static function lines(false|string $comment): array
    {
        // a carriage return before a new line goes with the spaces at the end of a line
        return array_map(
            static fn(string $line): string => rtrim((string) preg_replace('{^\s*(?:/\*\*|\*/|\*(?!/))?\s?|\s*\*/\s*$}', '', $line)),
            explode("\n", $comment === false ? '' : $comment),
        );
    }
}
