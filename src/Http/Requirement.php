<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use InvalidArgumentException;

/**
 * One way in: a security scheme, by the name it has in components.securitySchemes, and the roles it has to carry.
 * The roles of a route become a 403 next to the 401 of the scheme; in a 3.0 document they cannot be written, only
 * the scheme is.
 */
final readonly class Requirement
{
    /**
     * @param list<string> $roles
     */
    public function __construct(
        public string $scheme,
        public array $roles = [],
    ) {
        if ($scheme === '') {
            throw new InvalidArgumentException('A requirement names its security scheme.');
        }

        foreach ($roles as $role) {
            if ($role === '') {
                throw new InvalidArgumentException(\sprintf('A role of scheme "%s" is an empty string.', $scheme));
            }
        }
    }
}
