<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

/**
 * Where a part of a rule stands: which keys may be missing there, and the path of the shape for messages.
 *
 * @internal
 */
final readonly class Scope
{
    /**
     * @param list<list<int|string>> $missing  paths that may be missing: their prefixes are not required
     * @param bool                   $required whether rules here make keys required at all
     * @param string                 $prefix   the path of the current shape, as in messages: "items.*"
     */
    public function __construct(
        private array $missing = [],
        private bool $required = true,
        private string $prefix = '',
    ) {}

    /**
     * @param list<int|string> $path
     */
    public function optional(array $path): self
    {
        return new self([...$this->missing, $path], $this->required, $this->prefix);
    }

    public function withoutRequired(): self
    {
        return new self($this->missing, false, $this->prefix);
    }

    /**
     * The scope of the elements of the value at $path: a fresh shape, nothing optional yet.
     *
     * @param list<int|string> $path
     */
    public function element(array $path): self
    {
        return new self([], $this->required, $this->label([...$path, '*']));
    }

    /**
     * @param list<int|string> $path
     */
    public function mayBeMissing(array $path): bool
    {
        if (!$this->required) {
            return true;
        }

        foreach ($this->missing as $missing) {
            if (\array_slice($missing, 0, \count($path)) === $path) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<int|string> $path
     */
    public function label(array $path): string
    {
        return implode('.', array_filter([$this->prefix, ...$path], static fn(int|string $part): bool => $part !== ''));
    }
}
