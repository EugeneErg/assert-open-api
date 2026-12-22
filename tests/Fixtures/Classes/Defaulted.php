<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Classes;

use DateTimeImmutable;
use EugeneErg\Assert\Attributes as A;

final class Defaulted
{
    public bool $later = false;

    /**
     * @param list<string>       $tags
     * @param array<string, int> $stock
     * @param array<string, int> $empty
     * @param list<mixed>        $dates
     */
    public function __construct(
        public string $name = 'x',
        public int $page = 1,
        public float $rate = 0.5,
        public float $whole = 2,
        public ?string $none = null,
        public ?string $some = 'y',
        public Status $status = Status::Paid,
        public DateTimeImmutable $since = new DateTimeImmutable('2020-01-01'),
        #[A\Each(new A\Type('string'))]
        public array $tags = ['a', 'b'],
        #[A\Type('object')]
        public array $stock = ['a' => 1],
        #[A\Type('object')]
        public array $empty = [],
        #[A\Each(new A\Type('mixed'))]
        public array $dates = [1, new DateTimeImmutable('2020-01-01')],
        public int|string $code = 5,
        #[A\In([1, 2])]
        public int $level = 2,
        #[A\In([1, 2.5])]
        public float|int $half = 2.5,
        #[A\In([1, 2.5])]
        public float|int $one = 1,
        #[A\In([true])]
        public bool $on = true,
        #[A\In([true, false])]
        public bool $either = false,
        #[A\In(['1', 2])]
        public int|string $mixed = 2,
        #[A\In(['1', 2])]
        public int|string $loose = 1,
        #[A\In(['a'])]
        public string $refused = 'b',
        #[A\In(['a', 'b'])]
        #[A\Regex('/^[a-z]/')]
        #[A\Regex('/[a-z]$/D')]
        public string $composed = 'b',
        #[A\Type('int')]
        public mixed $integer = 'no',
        #[A\Type('string')]
        public mixed $string = 1,
        #[A\Type('float')]
        public mixed $number = 'no',
        #[A\Type('float')]
        public mixed $fraction = 0.5,
        #[A\Type('float')]
        public mixed $count = 3,
        #[A\Type('bool')]
        public mixed $boolean = 1,
        #[A\Each(new A\Type('string'))]
        public mixed $list = 'no',
        #[A\Type('object')]
        public mixed $map = [1],
    ) {}
}
