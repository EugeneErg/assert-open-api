<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

final class Tagged
{
    /** @var int the text */
    public int $named = 0;

    /**
     * @var int<0, 9>
     *
     * Not of the tag
     */
    public int $bare = 0;

    /** @var null|callable(): int of a callable */
    public mixed $callable = null;

    /** @variable int not a tag of this name */
    public int $other = 0;

    public int $sum;

    /**
     * @param int<1, 2> $a
     * @param int<0, 9> $named the text of the property goes first
     * @param int       $a     the second is not read
     * @param           $b     without a type
     *
     * @throws void
     *              not of the parameter
     */
    public function __construct(int $a, int $b, int $d, int $named)
    {
        $this->sum = $a + $b + $d;
        $this->named = $named;
    }
}
