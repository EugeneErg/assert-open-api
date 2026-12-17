<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use RuntimeException;

/**
 * The document of the routes and the base cannot be one document: the message says where and what to do.
 */
final class MergeException extends RuntimeException
{
    public function __construct(
        public readonly string $place,
        string $message,
    ) {
        parent::__construct($place . ': ' . $message);
    }
}
