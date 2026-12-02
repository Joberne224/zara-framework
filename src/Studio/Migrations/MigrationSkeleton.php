<?php

declare(strict_types=1);

namespace Zara\Studio\Migrations;

use InvalidArgumentException;
use Zara\Database\Migrations\Internal\MigrationNameResolver;

/**
 * Creates a new migration file from the framework's plain stub, exactly like
 * make:migration does on the console: a Y_m_d_His timestamp prefix plus a
 * normalized snake_case action, a matching PascalCase class name, and the
 * application's migration namespace. The file lands in database/migrations/
 * at the project root, where MigrationFileScanner is the only reader that
 * matters — the class is reconstructed from the file name by
 * MigrationClassResolver, never by autoloading.
 */
final class MigrationSkeleton
{
    public function __construct(
        private readonly string $migrationsPath,
        private readonly string $stubPath,
        private readonly string $namespace,
    ) {
    }

    /**
     * @return string the created file name (without directory)
     */
    public function create(string $name): string
    {
        $snake = MigrationNameResolver::toSnakeCase($name);
        if ($snake === '' || preg_match('/^[a-z][a-z0-9_]*$/', $snake) !== 1) {
            throw new InvalidArgumentException(
                'Invalid migration name: use letters and numbers (e.g. "create users table").'
            );
        }

        $fileName = date('Y_m_d_His') . '_' . $snake . '.php';
        $target = rtrim($this->migrationsPath, '/') . '/' . $fileName;
        if (is_file($target)) {
            throw new InvalidArgumentException('A migration with this name already exists.');
        }

        $stub = file_get_contents($this->stubPath);
        if ($stub === false) {
            throw new InvalidArgumentException('The migration stub is missing from the framework.');
        }

        $content = str_replace(
            ['{{ namespace }}', '{{ class }}'],
            [rtrim($this->namespace, '\\'), MigrationNameResolver::toPascalCase($snake)],
            $stub,
        );

        if (!is_dir($this->migrationsPath)) {
            mkdir($this->migrationsPath, 0775, true);
        }
        if (file_put_contents($target, $content) === false) {
            throw new InvalidArgumentException('The migration file could not be created.');
        }

        return $fileName;
    }
}
