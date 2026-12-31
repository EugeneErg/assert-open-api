<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

/**
 * An action of the controller the others extend.
 */
abstract class Controller
{
    final public function ping(): void {}
}
