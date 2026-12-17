<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Registry;

use EugeneErg\Assert\Attributes as A;
use Psr\Http\Message\UploadedFileInterface;
use SplFileInfo;

/**
 * Files of every kind a request carries: of PSR-7, and an SplFileInfo (Symfony and Laravel extend it).
 */
final readonly class Attachment
{
    /**
     * @param list<UploadedFileInterface> $more
     */
    public function __construct(
        public UploadedFileInterface $psr,
        public ?SplFileInfo $preview = null,
        #[A\Each(UploadedFileInterface::class)]
        public array $more = [],
    ) {}
}
