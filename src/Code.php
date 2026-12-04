<?php

declare(strict_types=1);

namespace EugeneErg\AssertOpenApi;

/**
 * A piece of PHP code: a value, a call with arguments, a chain of method calls.
 *
 * It goes on one line when it fits, otherwise one argument or one method per line.
 *
 * @internal
 */
final readonly class Code
{
    private const int WIDTH = 100;

    /**
     * @param null|list<self> $arguments null for a value, a list for a call or an array
     * @param list<self>      $methods   calls chained after this one
     */
    public function __construct(
        public string $head,
        public ?array $arguments = null,
        public string $open = '(',
        public string $close = ')',
        public array $methods = [],
    ) {}

    public static function call(string $head, self ...$arguments): self
    {
        $list = [];

        foreach ($arguments as $argument) {
            $list[] = $argument;
        }

        return new self($head, $list);
    }

    /**
     * The same code written after a prefix: a key of an array, "->".
     */
    public function after(string $prefix): self
    {
        return new self($prefix . $this->head, $this->arguments, $this->open, $this->close, $this->methods);
    }

    public function chain(self $method): self
    {
        return new self($this->head, $this->arguments, $this->open, $this->close, [...$this->methods, $method->after('->')]);
    }

    public function inline(): string
    {
        $code = $this->head . ($this->arguments === null ? '' : $this->open . implode(', ', array_map(static fn(self $argument): string => $argument->inline(), $this->arguments)) . $this->close);

        foreach ($this->methods as $method) {
            $code .= $method->inline();
        }

        return $code;
    }

    public function render(int $indent = 0): string
    {
        $inline = $this->inline();

        if ($indent + \strlen($inline) <= self::WIDTH && !str_contains($inline, "\n")) {
            return $inline;
        }

        $inner = str_repeat(' ', $indent + 4);
        $code = (new self($this->head, $this->arguments, $this->open, $this->close))->inline();

        if (($this->arguments ?? []) !== [] && ($this->methods === [] || $indent + \strlen($code) > self::WIDTH || str_contains($code, "\n"))) {
            $code = $this->head . $this->open . "\n";

            foreach ($this->arguments as $argument) {
                $code .= $inner . $argument->render($indent + 4) . ",\n";
            }

            $code .= str_repeat(' ', $indent) . $this->close;
        }

        foreach ($this->methods as $method) {
            $code .= "\n" . $inner . $method->render($indent + 4);
        }

        return $code;
    }
}
