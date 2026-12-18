<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use EugeneErg\AssertOpenApi\Note;
use EugeneErg\AssertOpenApi\Unexpressed;

/**
 * What the operations of a document could not say, or say with something to look at: the requirements of routes.
 *
 * @internal
 */
final class Remarks
{
    /** @var list<Unexpressed> */
    public array $unexpressed = [];

    /** @var list<Note> */
    public array $notes = [];
}
