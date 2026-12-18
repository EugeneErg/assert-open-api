<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\AssertOpenApi\Note;
use EugeneErg\AssertOpenApi\Unexpressed;
use EugeneErg\OpenApi\Openapi;

/**
 * The document of the routes, and what of their classes the schemas could not say: a command that writes it can
 * tell the rules the document is looser than.
 */
final readonly class Document
{
    /**
     * @param list<Unexpressed>           $unexpressed
     * @param array<string, class-string> $classes     the class of each schema of components, by its name: what
     *                                                 brought it into the document
     * @param list<Note>                  $notes       rules the document says that are worth a second look
     */
    public function __construct(
        public Openapi $openapi,
        public array $unexpressed,
        public array $classes = [],
        public array $notes = [],
    ) {}
}
