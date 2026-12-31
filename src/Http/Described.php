<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

/**
 * The routes an adapter described for the document, and what of the others it could not: a warning each.
 */
final readonly class Described
{
    /**
     * @param list<RouteDescription> $routes
     * @param list<string>           $warnings
     */
    public function __construct(
        public array $routes,
        public array $warnings = [],
    ) {}
}
