<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

use EugeneErg\RegularExpression\Ecma262\Issue;
use EugeneErg\RegularExpression\Ecma262\Translator;
use EugeneErg\RegularExpression\Ecma262\UntranslatableException;
use EugeneErg\RegularExpression\RegularExpressionException;

/**
 * A pattern of a schema, of ECMA-262, as one of PCRE for preg_match(): the same strings match on both sides, read
 * under the flag u as validators read JSON Schema (eugene-erg/regular-expression translates, or says why it cannot).
 */
final readonly class PcrePattern
{
    /**
     * @param string $pattern with its delimiters and flags: '/^[0-9]+$/Du'
     */
    private function __construct(
        public string $pattern,
    ) {}

    /**
     * The pattern, or why PCRE has none for it.
     */
    public static function of(string $pattern): self|string
    {
        try {
            return new self((string) (new Translator())->toPcre($pattern));
        } catch (UntranslatableException $exception) {
            return 'a pattern PCRE has no equivalent for: ' . implode('; ', array_map(
                static fn(Issue $issue): string => \sprintf('%s at %d: %s', $issue->construct, $issue->offset, $issue->reason),
                $exception->issues,
            ));
        } catch (RegularExpressionException) {
            return 'a pattern that is not of ECMA-262';
        }
    }
}
