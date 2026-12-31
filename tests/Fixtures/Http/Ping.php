<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

/**
 * A controller of one action, its name without "Controller".
 */
final class Ping
{
    public function __invoke(): void {}
}
