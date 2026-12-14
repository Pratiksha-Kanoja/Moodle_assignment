<?php

declare(strict_types=1);

namespace EnrolmentSync\Mcp;

/**
 * A signed statement "this exact file content was previewed at time T".
 * apply_import accepts only a token issued by preview_import for the same
 * path and the same bytes (sha256), so a changed file needs a new preview.
 */
final class PreviewToken
{
    public function __construct(
        private readonly string $secret,
        private readonly int $ttlSeconds = 3600,
        private readonly ?\Closure $clock = null,
    ) {
        if (strlen($secret) < 16) {
            throw new \InvalidArgumentException('The token secret must be at least 16 bytes.');
        }
    }

    public function issue(string $realPath, string $sha256): string
    {
        $payload = self::b64(json_encode([
            'p' => $realPath,
            'h' => $sha256,
            'e' => $this->now() + $this->ttlSeconds,
        ], JSON_THROW_ON_ERROR));
        return $payload . '.' . $this->sign($payload);
    }

    /** @return string|null null when valid, otherwise why the token is refused */
    public function verify(string $token, string $realPath, string $sha256): ?string
    {
        $parts = explode('.', $token);
        if (count($parts) !== 2 || !hash_equals($this->sign($parts[0]), $parts[1])) {
            return 'The token was not issued by preview_import.';
        }
        $data = json_decode((string) base64_decode(strtr($parts[0], '-_', '+/')), true);
        if (!is_array($data)) {
            return 'The token is malformed.';
        }
        if (($data['p'] ?? null) !== $realPath) {
            return 'The token was issued for a different file.';
        }
        if (($data['h'] ?? null) !== $sha256) {
            return 'The file has changed since it was previewed; preview it again.';
        }
        if (($data['e'] ?? 0) < $this->now()) {
            return 'The token has expired; preview the file again.';
        }
        return null;
    }

    private function sign(string $payload): string
    {
        return self::b64(hash_hmac('sha256', $payload, $this->secret, true));
    }

    private static function b64(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }

    private function now(): int
    {
        return $this->clock !== null ? ($this->clock)() : time();
    }
}
