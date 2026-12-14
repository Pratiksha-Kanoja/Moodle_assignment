<?php

declare(strict_types=1);

namespace EnrolmentSync;

/**
 * Settings come from environment variables, optionally seeded from a .env
 * file in the project root (real environment variables win).
 */
final readonly class Config
{
    public function __construct(
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
        public string $timezone,
        public string $storageDir,
        public string $tokenSecret,
    ) {
    }

    /** @param array<string, string> $env */
    public static function fromEnvironment(?array $env = null, ?string $projectRoot = null): self
    {
        $projectRoot ??= dirname(__DIR__);
        $env ??= self::environment($projectRoot);
        $get = static fn (string $name, ?string $default = null): ?string =>
            (isset($env[$name]) && $env[$name] !== '') ? $env[$name] : $default;

        $missing = array_filter(['DB_NAME', 'DB_USER', 'DB_PASSWORD'], static fn (string $n): bool => $get($n) === null);
        if ($missing !== []) {
            throw new \InvalidArgumentException(
                'Missing configuration: ' . implode(', ', $missing)
                . '. Set them in the environment or in .env (see .env.example).',
            );
        }
        $port = $get('DB_PORT', '5432');
        if (!ctype_digit((string) $port)) {
            throw new \InvalidArgumentException("DB_PORT must be a number, got \"{$port}\".");
        }

        return new self(
            dbHost: (string) $get('DB_HOST', 'localhost'),
            dbPort: (int) $port,
            dbName: (string) $get('DB_NAME'),
            dbUser: (string) $get('DB_USER'),
            dbPassword: (string) $get('DB_PASSWORD'),
            timezone: (string) $get('SYNC_TIMEZONE', 'Pacific/Auckland'),
            storageDir: (string) $get('SYNC_STORAGE_DIR', $projectRoot . '/storage'),
            tokenSecret: (string) $get('SYNC_TOKEN_SECRET', ''),
        );
    }

    /** @return array<string, string> */
    private static function environment(string $projectRoot): array
    {
        $env = [];
        $file = $projectRoot . '/.env';
        if (is_readable($file)) {
            foreach (file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
                $line = trim($line);
                if ($line === '' || $line[0] === '#' || !str_contains($line, '=')) {
                    continue;
                }
                [$name, $value] = explode('=', $line, 2);
                $env[trim($name)] = trim(trim($value), "\"'");
            }
        }
        foreach (getenv() as $name => $value) {
            $env[$name] = $value;
        }
        return $env;
    }
}
