<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Generated;

enum Status: string
{
    case New = 'new';
    case InProgress = 'in-progress';
    case Paid = 'paid';
}
