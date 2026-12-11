<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

enum Status: string
{
    case New = 'new';
    case Paid = 'paid';
}
