<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\RegularExpression\Ecma262\Issue;
use EugeneErg\RegularExpression\Ecma262\Translator;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\Lint\Finding;
use EugeneErg\RegularExpression\Lint\Linter;
use EugeneErg\RegularExpression\RegularExpression;
use EugeneErg\RegularExpression\RegularExpressionException;

/**
 * A pattern of PCRE as one of ECMA-262, which JSON Schema speaks: the same strings match on both sides
 * (eugene-erg/regular-expression translates, or says why it cannot), with what is worth a second look in it.
 */
final readonly class EcmaPattern
{
    /** the findings of the linter a pattern in a document is worth a second look for */
    private const array LOOK_AT = ['redos' => true, 'anchor.dollarNewline' => true];

    /**
     * @param array<string> $notes
     */
    private function __construct(
        public string $pattern,
        public array $notes,
        public RegularExpression $regex,
    ) {}

    /**
     * The pattern, or why ECMA-262 has none for it.
     */
    public static function of(mixed $pattern): self|string
    {
        if (!\is_string($pattern)) {
            return 'a pattern that is not a string';
        }

        try {
            $regex = RegularExpression::fromPattern($pattern);
            $translation = (new Translator())->fromPcre($regex);
        } catch (UntranslatableException $exception) {
            return 'a pattern ECMA-262 has no equivalent for: ' . implode('; ', array_map(
                static fn(Issue $issue): string => \sprintf('%s at %d: %s', $issue->construct, $issue->offset, $issue->reason),
                $exception->issues,
            ));
        } catch (RegularExpressionException) {
            // PHP's own words differ from version to version; the rule itself says them when it runs
            return 'a pattern PCRE does not compile';
        }

        return new self($translation->pattern, array_map(
            static fn(Finding $finding): string => \sprintf('`%s`: %s', $finding->part, $finding->message),
            array_filter(self::findings($regex), static fn(Finding $finding): bool => isset(self::LOOK_AT[$finding->rule])),
        ), $regex);
    }

    /**
     * @return list<Finding>
     */
    private static function findings(RegularExpression $regex): array
    {
        try {
            return Linter::default()->lint($regex);
        } catch (RegularExpressionException) {
            return [];
        }
    }
}
