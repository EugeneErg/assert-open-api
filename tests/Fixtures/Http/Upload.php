<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Tests\Fixtures\Http;

use EugeneErg\Assert\Attributes as A;
use EugeneErg\AssertHttp\Attributes\FromRequest;
use SplFileInfo;

/**
 * Files in a body of multipart/form-data: one, and a list of them.
 */
#[FromRequest]
final readonly class Upload
{
    /**
     * @param list<SplFileInfo> $attachments
     */
    public function __construct(
        public SplFileInfo $file,
        #[A\Each(SplFileInfo::class)]
        public array $attachments = [],
    ) {}
}
