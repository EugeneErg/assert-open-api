<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

use EugeneErg\Assert\Attributes as A;
use EugeneErg\AssertHttp\Attributes as Http;

/**
 * Speaks to those who work on the class: not for the document.
 */
final class Described
{
    /**
     * The city
     * of the shop.
     *
     * As the post
     * writes it.
     *
     * @var string not this one
     */
    public string $city = '';

    /** @var array<string, int> the stock, by the code of the goods */
    #[A\Each(new A\Type('int'))]
    public array $stock = [];

    /**
     * @param string      $name   the name of the shop,
     *                            as its sign has it
     * @param Status      $status - whether it is open
     * @param null|Line   $line   the line sold most
     * @param Line        $first  the line sold first
     * @param int|string  $code   its code
     * @param int         $id     its number
     * @param null|string $phone  its phone
     */
    public function __construct(
        public string $name,
        public Status $status,
        public ?Line $line,
        public Line $first,
        public int|string $code,
        #[Http\Path]
        public int $id,
        public string $plain,
        /** The phone, for the couriers. */
        #[A\Regex('/^\+/')]
        #[A\Regex('/\d$/D')]
        public ?string $phone,
        #[A\In(['a', 'b'])]
        #[A\Regex('/^[a-z]/')]
        #[A\Regex('/[a-z]$/D')]
        /** The kind. */
        public string $kind,
        /** Of whole kilograms. */
        public int $weight,
        /** Out of five. */
        public float $rating,
        /** Whether it sells online. */
        public bool $online,
        /** Of the old API. */
        #[A\Type('null')]
        public mixed $nothing,
        #[A\Regex('/^a/')]
        #[A\Regex('/z$/D')]
        /** Of an empty string too. */
        public string|int $mixed,
        public bool $undocumented,
    ) {}
}
