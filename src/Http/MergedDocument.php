<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\OpenApi\Serialization\EncoderInterface;
use stdClass;

/**
 * The document of the routes laid into an older one: the tree of the document, what of the older one it replaced,
 * and what deserves a look.
 */
final readonly class MergedDocument
{
    /**
     * @param list<string> $replaced the operations of the base the routes describe anew (`GET /orders/{id}`), and
     *                               the components of the base nothing needs any longer (`components.schemas.Order`):
     *                               the ordinary steps of a migration
     * @param list<string> $warnings what differs between the two in a way the merge had to settle
     */
    public function __construct(
        public stdClass $document,
        public array $replaced,
        public array $warnings,
    ) {}

    public function encode(EncoderInterface $encoder): string
    {
        return $encoder->encode($this->document);
    }
}
