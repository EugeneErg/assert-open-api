<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Registry;

use EugeneErg\AssertOpenApi\SchemaName;

#[SchemaName('Not a name')]
final readonly class Misnamed
{
    public function __construct(
        public int $id,
    ) {}
}
