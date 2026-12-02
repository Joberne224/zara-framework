<?php

declare(strict_types=1);

namespace Zara\Config\Editor;

/**
 * The framework's own knowledge of configuration keys: which ones exist, what
 * type they have, which values must never be displayed, and which prefixes an
 * application may extend. Unknown keys stay visible but read-only.
 */
final class EnvSchema
{
    private const SECRET_PATTERN = '/(?:PASS|PASSWORD|HASH|SECRET|KEY|TOKEN|DSN)$/i';
    private const NAME_PATTERN = '/^[A-Za-z_][A-Za-z0-9_]{0,62}$/D';

    private const ALLOWED_PREFIXES = ['APP_', 'DB_', 'STUDIO_', 'CACHE_', 'REDIS_', 'MAIL_', 'ZARA_'];

    /** @var array<string, string> key => type spec */
    private const KNOWN_KEYS = [
        'APP_ENV' => 'enum:dev,development,local,staging,prod,production',
        'APP_DEBUG' => 'bool',
        'APP_URL' => 'url',
        'DB_DRIVER' => 'enum:mysql,sqlite,pgsql',
        'DB_HOST' => 'string',
        'DB_PORT' => 'int',
        'DB_NAME' => 'string',
        'DB_USER' => 'string',
        'DB_PASS' => 'secret',
        'DB_PASSWORD' => 'secret',
        'STUDIO_USER' => 'string',
        'STUDIO_PASSWORD_HASH' => 'secret',
        'STUDIO_PERMISSIONS' => 'string',
        'STUDIO_MYSQL_ADMIN_HOST' => 'string',
        'STUDIO_MYSQL_ADMIN_PORT' => 'int',
        'STUDIO_MYSQL_ADMIN_USER' => 'string',
        'STUDIO_MYSQL_ADMIN_PASS' => 'secret',
        'STUDIO_MYSQL_ADMIN_SSL_CA' => 'string',
        'STUDIO_PG_ADMIN_HOST' => 'string',
        'STUDIO_PG_ADMIN_PORT' => 'int',
        'STUDIO_PG_ADMIN_USER' => 'string',
        'STUDIO_PG_ADMIN_PASS' => 'secret',
        'STUDIO_PG_ADMIN_SSL_CA' => 'string',
        'STUDIO_MAX_QUERY_BYTES' => 'int',
        'STUDIO_MAX_DISPLAY_ROWS' => 'int',
        'STUDIO_MAX_DISPLAY_CELL_BYTES' => 'int',
        'CACHE_DRIVER' => 'enum:file,sqlite,redis',
        'REDIS_HOST' => 'string',
        'REDIS_PORT' => 'int',
        'REDIS_PASSWORD' => 'secret',
        'MAIL_DSN' => 'secret',
    ];

    public function isKnown(string $key): bool
    {
        return isset(self::KNOWN_KEYS[$key]);
    }

    /** Known keys and allowed application prefixes may be created. */
    public function isCreatable(string $key): bool
    {
        return $this->isKnown($key) || $this->hasAllowedPrefix($key);
    }

    public function isSecret(string $key): bool
    {
        $spec = self::KNOWN_KEYS[$key] ?? null;

        return ($spec === 'secret') || preg_match(self::SECRET_PATTERN, $key) === 1;
    }

    /** @return list<string> */
    public function groups(): array
    {
        return ['Application', 'Database', 'Studio', 'Cache', 'Mail', 'Other'];
    }

    public function groupOf(string $key): string
    {
        $prefix = strtok($key, '_') ?: 'Other';
        $groups = [
            'APP' => 'Application',
            'DB' => 'Database',
            'STUDIO' => 'Studio',
            'CACHE' => 'Cache',
            'REDIS' => 'Cache',
            'MAIL' => 'Mail',
        ];

        return $groups[$prefix] ?? 'Other';
    }

    /** Human-readable type tag for the dashboard. */
    public function typeLabel(string $key): string
    {
        $spec = self::KNOWN_KEYS[$key] ?? (preg_match(self::SECRET_PATTERN, $key) === 1 ? 'secret' : 'string');

        return str_starts_with($spec, 'enum:') ? 'enum' : $spec;
    }

    /**
     * Returns null when valid, or an English error message for the dashboard.
     */
    public function validate(string $key, string $value): ?string
    {
        if (preg_match(self::NAME_PATTERN, $key) !== 1) {
            return 'Invalid key name: use 1 to 63 letters, numbers, and underscores, starting with a letter or underscore.';
        }
        if (!$this->isCreatable($key)) {
            return 'This key is outside the framework allowlist and cannot be created here.';
        }

        $spec = self::KNOWN_KEYS[$key] ?? null;
        if ($spec === null) {
            return null; // allowed application key, no framework constraint
        }
        if ($spec === 'bool' && !in_array(strtolower($value), ['true', 'false'], true)) {
            return 'This key expects "true" or "false".';
        }
        if ($spec === 'int' && preg_match('/^[1-9]\d*$/D', $value) !== 1) {
            return 'This key expects a positive integer.';
        }
        if ($spec === 'url' && filter_var($value, FILTER_VALIDATE_URL) === false) {
            return 'This key expects a valid URL.';
        }
        if (str_starts_with($spec, 'enum:')) {
            $allowed = explode(',', substr($spec, 5));
            if (!in_array(strtolower($value), array_map('strtolower', $allowed), true)) {
                return 'This key expects one of: ' . implode(', ', $allowed) . '.';
            }
        }

        return null;
    }

    private function hasAllowedPrefix(string $key): bool
    {
        foreach (self::ALLOWED_PREFIXES as $prefix) {
            if (str_starts_with($key, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
