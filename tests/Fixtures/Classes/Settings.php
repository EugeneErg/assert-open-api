<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

/**
 * Properties with and without defaults in turn.
 */
final class Settings
{
    public int $first = 1;

    // @phpstan-ignore property.uninitialized
    public int $second;

    public int $third = 3;

    // @phpstan-ignore property.uninitialized
    public int $fourth;
}
