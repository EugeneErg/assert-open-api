<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi\Http;

use InvalidArgumentException;

/**
 * A response a route declares with #[Responds]: the status, and the class of the body with the media type it is
 * written in — or neither, for a response without a body (204).
 */
final readonly class ResponseDescription
{
    /**
     * @param null|class-string $class
     */
    public function __construct(
        public int $status,
        public ?string $class = null,
        public ?string $mediaType = null,
    ) {
        if ($status < 100 || $status > 599) {
            throw new InvalidArgumentException(\sprintf('%d is not an HTTP status.', $status));
        }

        if ($class !== null && !class_exists($class)) {
            throw new InvalidArgumentException(\sprintf('There is no class %s for the body of response %d.', $class, $status));
        }

        if (($class === null) !== ($mediaType === null)) {
            throw new InvalidArgumentException(\sprintf(
                'The response %d names both the class of its body and its media type, or neither.',
                $status,
            ));
        }
    }

    /**
     * Whether the response has a body: a class and its media type.
     *
     * @phpstan-assert-if-true !null $this->class
     * @phpstan-assert-if-true !null $this->mediaType
     */
    public function hasBody(): bool
    {
        return $this->class !== null;
    }
}
