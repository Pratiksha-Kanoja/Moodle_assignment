<?php

declare(strict_types=1);

namespace EnrolmentSync\Http;

final class Response
{
    /**
     * @param array<string, string> $headers
     * @param string|\Closure(resource): void $body
     */
    private function __construct(
        public readonly int $status,
        public readonly array $headers,
        public readonly string|\Closure $body,
    ) {
    }

    public static function json(mixed $data, int $status = 200): self
    {
        return new self(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE),
        );
    }

    public static function error(int $status, string $message, ?string $code = null): self
    {
        return self::json(['error' => ['message' => $message, 'code' => $code]], $status);
    }

    /** @param \Closure(resource): void $writer */
    public static function stream(string $contentType, string $fileName, \Closure $writer): self
    {
        return new self(200, [
            'Content-Type' => $contentType,
            'Content-Disposition' => 'attachment; filename="' . $fileName . '"',
        ], $writer);
    }

    public function send(): void
    {
        http_response_code($this->status);
        foreach ($this->headers as $name => $value) {
            header("{$name}: {$value}");
        }
        if (is_string($this->body)) {
            echo $this->body;
            return;
        }
        $out = fopen('php://output', 'wb');
        ($this->body)($out);
        fclose($out);
    }

    /** For tests: the body as a string. */
    public function content(): string
    {
        if (is_string($this->body)) {
            return $this->body;
        }
        $out = fopen('php://memory', 'w+b');
        ($this->body)($out);
        rewind($out);
        $content = (string) stream_get_contents($out);
        fclose($out);
        return $content;
    }
}
