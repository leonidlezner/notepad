<?php

declare(strict_types=1);

namespace Notebook;

final class Response
{
    /** @var array<string, string> name as given => value */
    private array $headers = [];

    /** @var array<string, string> lowercase name => name as given */
    private array $names = [];

    /**
     * @param array<string, string> $headers
     */
    public function __construct(private int $status = 200, private string $body = '', array $headers = [])
    {
        foreach ($headers as $name => $value) {
            $this->setHeader($name, $value);
        }
    }

    private function setHeader(string $name, string $value): void
    {
        $lower = strtolower($name);
        if (isset($this->names[$lower])) {
            unset($this->headers[$this->names[$lower]]);
        }
        $this->names[$lower] = $name;
        $this->headers[$name] = $value;
    }

    public static function json(mixed $data, int $status = 200): self
    {
        $body = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        return new self($status, $body, ['Content-Type' => 'application/json']);
    }

    public function status(): int
    {
        return $this->status;
    }

    public function body(): string
    {
        return $this->body;
    }

    /** @return array<string, string> */
    public function headers(): array
    {
        return $this->headers;
    }

    public function header(string $name): ?string
    {
        $actual = $this->names[strtolower($name)] ?? null;
        return $actual === null ? null : $this->headers[$actual];
    }

    public function withHeader(string $name, string $value): self
    {
        $copy = clone $this;
        $copy->setHeader($name, $value);
        return $copy;
    }

    public function decoded(): mixed
    {
        return json_decode($this->body, true);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header($name . ': ' . $value);
        }
        echo $this->body;
    }
}
