<?php

declare(strict_types=1);

namespace Zara\Database\Admin;

use InvalidArgumentException;
use RuntimeException;
use Zara\Database\Admin\Driver\MysqlDatabaseAdminGateway;
use Zara\Database\DatabaseInterface;
use Zara\Database\MysqlDatabase;
use Zara\Database\Schema\Blueprint;
use Zara\Database\Schema\ColumnType;
use Zara\Database\Schema\Schema;
use Zara\Database\Schema\SchemaGrammarFactory;

/** Application service coordinating MySQL inspection and Zara schema operations. */
final class DatabaseAdminService
{
    /** @var list<string> */
    private const SYSTEM_DATABASES = ['information_schema', 'mysql', 'performance_schema', 'sys'];

    private readonly ?MysqlDatabaseAdminGateway $mysql;
    private readonly ?Schema $schema;

    public function __construct(private readonly DatabaseInterface $database)
    {
        if ($database instanceof MysqlDatabase) {
            $this->mysql = new MysqlDatabaseAdminGateway($database);
            $this->schema = new Schema($database, SchemaGrammarFactory::forDatabase($database));
        } else {
            $this->mysql = null;
            $this->schema = null;
        }
    }

    public function isSupported(): bool
    {
        return $this->mysql !== null;
    }

    public function activeDatabase(): string
    {
        return (string) ($this->connectionInfo()['database'] ?? '');
    }

    /** @return array<string, mixed> */
    public function connectionInfo(): array
    {
        return $this->database instanceof MysqlDatabase
            ? $this->database->getProfilerInfo()
            : ['driver' => 'unsupported'];
    }

    /** @return array<string, mixed> */
    public function overview(?string $requestedDatabase = null): array
    {
        $mysql = $this->mysql();
        $databaseNames = $mysql->databaseNames();
        if ($databaseNames === []) {
            throw new RuntimeException('No databases are accessible to the current SQL account.');
        }

        $selected = $requestedDatabase !== null && $requestedDatabase !== ''
            ? $requestedDatabase
            : $this->activeDatabase();
        $this->assertDatabaseAvailable($selected, $databaseNames);
        $tables = $mysql->tables($selected);
        $bytes = array_sum(array_map(
            static fn (array $table): int => (int) ($table['size_bytes'] ?? 0),
            $tables,
        ));

        return [
            'databaseNames' => $databaseNames,
            'selectedDatabase' => $selected,
            'activeDatabase' => $this->activeDatabase(),
            'schema' => $mysql->schema($selected),
            'tables' => $tables,
            'databaseCount' => count($databaseNames),
            'tableCount' => count($tables),
            'storageLabel' => $this->formatBytes((int) $bytes),
            'connection' => $this->connectionInfo(),
        ];
    }

    /**
     * Returns visible non-system databases with approximate table and storage totals.
     *
     * @return array{databases: list<array<string, mixed>>, databaseCount: int, tableCount: int, totalSizeBytes: int, storageLabel: string}
     */
    public function databaseInventory(): array
    {
        $rows = $this->mysql()->databaseInventory();
        $databaseCount = count($rows);
        $tableCount = 0;
        $totalSizeBytes = 0;

        foreach ($rows as &$row) {
            $row['table_count'] = (int) ($row['table_count'] ?? 0);
            $row['size_bytes'] = (int) ($row['size_bytes'] ?? 0);
            $row['size_label'] = $this->formatBytes($row['size_bytes']);
            $tableCount += $row['table_count'];
            $totalSizeBytes += $row['size_bytes'];
        }
        unset($row);

        return [
            'databases' => $rows,
            'databaseCount' => $databaseCount,
            'tableCount' => $tableCount,
            'totalSizeBytes' => $totalSizeBytes,
            'storageLabel' => $this->formatBytes($totalSizeBytes),
        ];
    }

    /** @return list<array<string, mixed>> */
    public function tables(string $database): array
    {
        $this->assertManagedDatabase($database);
        return $this->mysql()->tables($database);
    }

    /** @return list<array<string, mixed>> */
    public function columns(string $database, string $table): array
    {
        $this->assertManagedDatabase($database);
        $this->assertName($table, 'table');
        $this->assertBaseTableExists($database, $table);
        return $this->mysql()->columns($database, $table);
    }

    public function createDatabase(string $name, ?string $collation = null): void
    {
        $this->assertSupported();
        $this->assertName($name, 'database');
        $this->assertNotSystemDatabase($name);
        if ($this->mysql()->databaseExists($name)) {
            throw new InvalidArgumentException('A database with this name already exists.');
        }
        $this->mysql()->createDatabase($name, $collation);
    }

    /** @return list<array{name: string, charset: string, default: bool}> */
    public function collations(): array
    {
        return $this->mysql()->collations();
    }

    public function dropDatabase(string $name, string $confirmation): void
    {
        $this->assertSupported();
        $this->assertName($name, 'database');
        if ($confirmation !== $name) {
            throw new InvalidArgumentException('The confirmation must exactly match the database name.');
        }
        $this->assertNotSystemDatabase($name);
        if (strcasecmp($name, $this->activeDatabase()) === 0) {
            throw new InvalidArgumentException('The active application database is protected.');
        }
        if (!$this->mysql()->databaseExists($name)) {
            throw new InvalidArgumentException('Database is unavailable or not permitted for the current SQL account.');
        }
        $this->mysql()->dropDatabase($name);
    }

    public function createTable(string $database, string $table): void
    {
        $this->assertManagedDatabase($database);
        $this->assertName($table, 'table');
        if ($this->mysql()->baseTableExists($database, $table)) {
            throw new InvalidArgumentException('A table with this name already exists.');
        }

        if ($this->isActiveDatabase($database)) {
            $this->schema()->create($table, static function (Blueprint $blueprint): void {
                $blueprint->bigInteger('id')->unsigned()->autoIncrement();
            });
            return;
        }
        $this->mysql()->createTableInDatabase($database, $table);
    }

    public function dropTable(string $database, string $table, string $confirmation): void
    {
        $this->assertManagedDatabase($database);
        $this->assertName($table, 'table');
        if ($confirmation !== $table) {
            throw new InvalidArgumentException('The confirmation must exactly match the table name.');
        }
        $this->assertBaseTableExists($database, $table);

        if ($this->isActiveDatabase($database)) {
            $this->schema()->drop($table);
            return;
        }
        $this->mysql()->dropTableInDatabase($database, $table);
    }

    public function addColumn(string $database, string $table, string $column, string $type, int $length = 150): void
    {
        $this->assertManagedDatabase($database);
        $this->assertName($table, 'table');
        $this->assertName($column, 'column');
        $this->assertBaseTableExists($database, $table);
        $columnType = $this->columnType($type);
        if ($columnType === ColumnType::String && ($length < 1 || $length > 255)) {
            throw new InvalidArgumentException('VARCHAR length must be between 1 and 255.');
        }

        if ($this->isActiveDatabase($database)) {
            $this->schema()->table($table, static function (Blueprint $blueprint) use ($column, $columnType, $length): void {
                self::declareColumn($blueprint, $column, $columnType, $length)->nullable();
            });
            return;
        }
        $this->mysql()->addColumnInDatabase($database, $table, $column, $columnType, $length);
    }

    public function dropColumn(string $database, string $table, string $column, string $confirmation): void
    {
        $this->assertManagedDatabase($database);
        $this->assertName($table, 'table');
        $this->assertName($column, 'column');
        if ($confirmation !== $column) {
            throw new InvalidArgumentException('The confirmation must exactly match the column name.');
        }
        $columns = $this->columns($database, $table);
        if (count($columns) <= 1) {
            throw new InvalidArgumentException('The last column in a table cannot be deleted.');
        }
        $exists = false;
        foreach ($columns as $item) {
            if (($item['column_name'] ?? null) === $column) {
                $exists = true;
                break;
            }
        }
        if (!$exists) {
            throw new InvalidArgumentException('This column does not exist in the selected table.');
        }

        if ($this->isActiveDatabase($database)) {
            $this->schema()->table($table, static function (Blueprint $blueprint) use ($column): void {
                $blueprint->dropColumn($column);
            });
            return;
        }
        $this->mysql()->dropColumnInDatabase($database, $table, $column);
    }

    private function assertSupported(): void
    {
        if (!$this->isSupported()) {
            throw new RuntimeException('The first supported dialect for Zara Database Admin is MySQL.');
        }
    }

    private function assertManagedDatabase(string $database): void
    {
        $this->assertSupported();
        $this->assertName($database, 'database');
        $this->assertNotSystemDatabase($database);
        $this->assertDatabaseAvailable($database, $this->mysql()->databaseNames());
    }

    /** @param list<string> $databaseNames */
    private function assertDatabaseAvailable(string $database, array $databaseNames): void
    {
        $this->assertName($database, 'database');
        if (!in_array($database, $databaseNames, true)) {
            throw new InvalidArgumentException('Database is unavailable or not permitted for the current SQL account.');
        }
    }

    private function assertNotSystemDatabase(string $database): void
    {
        if (in_array(strtolower($database), self::SYSTEM_DATABASES, true)) {
            throw new InvalidArgumentException('MySQL system databases are protected.');
        }
    }

    private function assertBaseTableExists(string $database, string $table): void
    {
        if (!$this->mysql()->baseTableExists($database, $table)) {
            throw new InvalidArgumentException('Table is missing, inaccessible, or not modifiable.');
        }
    }

    private function assertName(string $name, string $kind): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/D', $name) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Invalid %s name: use 1 to 64 characters (letters, numbers, and underscores), with no spaces.',
                $kind,
            ));
        }
    }

    private function isActiveDatabase(string $database): bool
    {
        return strcasecmp($database, $this->activeDatabase()) === 0;
    }

    private function mysql(): MysqlDatabaseAdminGateway
    {
        $this->assertSupported();
        return $this->mysql;
    }

    private function schema(): Schema
    {
        $this->assertSupported();
        return $this->schema;
    }

    private function columnType(string $type): ColumnType
    {
        return match (strtolower($type)) {
            'varchar' => ColumnType::String,
            'text' => ColumnType::Text,
            'integer' => ColumnType::Integer,
            'bigint' => ColumnType::BigInteger,
            'decimal' => ColumnType::Decimal,
            'boolean' => ColumnType::Boolean,
            'date' => ColumnType::Date,
            'datetime' => ColumnType::DateTime,
            'json' => ColumnType::Json,
            default => throw new InvalidArgumentException('Unsupported column type.'),
        };
    }

    private static function declareColumn(Blueprint $blueprint, string $name, ColumnType $type, int $length): \Zara\Database\Schema\ColumnDefinition
    {
        return match ($type) {
            ColumnType::String => $blueprint->string($name, $length),
            ColumnType::Text => $blueprint->text($name),
            ColumnType::Integer => $blueprint->integer($name),
            ColumnType::BigInteger => $blueprint->bigInteger($name),
            ColumnType::Decimal => $blueprint->decimal($name, 10, 2),
            ColumnType::Boolean => $blueprint->boolean($name),
            ColumnType::Date => $blueprint->date($name),
            ColumnType::DateTime => $blueprint->dateTime($name),
            ColumnType::Json => $blueprint->json($name),
            default => throw new InvalidArgumentException('Unsupported column type.'),
        };
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1024 * 1024) return number_format($bytes / 1024, 1, '.', ',') . ' KB';
        if ($bytes < 1024 * 1024 * 1024) return number_format($bytes / (1024 * 1024), 1, '.', ',') . ' MB';
        return number_format($bytes / (1024 * 1024 * 1024), 1, '.', ',') . ' GB';
    }
}
