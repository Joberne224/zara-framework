<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use InvalidArgumentException;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Error\HttpException\NotFoundException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Exceptions\DatabaseException;
use Zara\Database\Admin\Driver\MysqlDatabaseAdminGateway;
use Zara\Database\MysqlDatabase;
use Zara\Database\Schema\Blueprint;
use Zara\Database\Schema\Exception\SchemaException;
use Zara\Database\Schema\Schema;
use Zara\Database\Schema\SchemaGrammarFactory;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Schema\Dto\ColumnInfo;
use Zara\Studio\Schema\Dto\LogicalType;
use Zara\View\Interfaces\ViewInterface;

final class StudioSchemaController
{
    private const FLASH_SUCCESS = 'studio.success';
    private const FLASH_ERROR = 'studio.error';
    private const PREVIEW_KEY = 'studio.schema.preview_fingerprint';

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioConnectionManager $connections,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function createTableForm(): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $tableEngines = [];
        $tableCollations = [];
        if ($this->databaseDriver() === 'mysql') {
            $database = $this->connections->database();
            if (!($database instanceof MysqlDatabase)) {
                throw new \LogicException('The active MySQL connection does not expose a MySQL database instance.');
            }
            $gateway = new MysqlDatabaseAdminGateway($database);
            $tableEngines = $gateway->engines();
            $tableCollations = $gateway->collations();
        }

        return $this->render([
            'pageTitle' => 'Create table · Studio',
            'mode' => 'create',
            'tableName' => '',
            'columns' => [$this->columnRow(0, ['name' => 'id', 'type' => 'integer', 'autoIncrement' => true, 'primary' => true])],
            'tableEngines' => $tableEngines,
            'tableCollations' => $tableCollations,
            'selectedTableEngine' => '',
            'selectedTableCollation' => '',
            'unavailableTableEngine' => '',
            'unavailableTableCollation' => '',
            'previewSql' => [],
            'previewFingerprint' => '',
            'formError' => '',
            'actionUrl' => $this->router->route('studio.schema.create'),
            'cancelUrl' => $this->router->route('studio.index'),
        ]);
    }

    public function createTable(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $this->assertCsrfToken($request);

        $post = $request->getPostParams();
        $tableName = trim($post->getString('table'));
        $columns = [];
        $intent = $post->getString('intent');
        $engine = trim($post->getString('engine'));
        $collation = trim($post->getString('collation'));
        $tableEngines = [];
        $tableCollations = [];
        $unavailableTableEngine = '';
        $unavailableTableCollation = '';

        try {
            $database = $this->connections->database();
            $supportsTableOptions = $this->databaseDriver() === 'mysql';
            if ($supportsTableOptions) {
                if (!($database instanceof MysqlDatabase)) {
                    throw new \LogicException('The active MySQL connection does not expose a MySQL database instance.');
                }
                $gateway = new MysqlDatabaseAdminGateway($database);
                $tableEngines = $gateway->engines();
                $tableCollations = $gateway->collations();
            } elseif ($engine !== '' || $collation !== '') {
                $unavailableTableEngine = $engine;
                $unavailableTableCollation = $collation;
                throw new InvalidArgumentException('Table engine and collation options are available only for MySQL.');
            }
            if ($engine !== '' && !in_array($engine, array_column($tableEngines, 'name'), true)) {
                $unavailableTableEngine = $engine;
                throw new InvalidArgumentException('Choose a storage engine supported by the MySQL server.');
            }
            if ($collation !== '' && !in_array($collation, array_column($tableCollations, 'name'), true)) {
                $unavailableTableCollation = $collation;
                throw new InvalidArgumentException('Choose a collation supported by the MySQL server.');
            }

            $columns = $this->columnRows($post->getArray('columns'));
            if (!in_array($intent, ['preview', 'create'], true)) {
                throw new InvalidArgumentException('Choose to preview or create the table.');
            }

            $blueprint = $this->blueprint($tableName, $columns, false);
            if ($engine !== '') {
                $blueprint->engine($engine);
            }
            if ($collation !== '') {
                $blueprint->collation($collation);
            }
            $grammar = SchemaGrammarFactory::forDatabase($database);
            $preview = $grammar->compileCreate($blueprint);
            $fingerprint = $this->fingerprint('create', $tableName, $preview);

            if ($intent === 'create') {
                if (!$this->hasConfirmedPreview($request, $fingerprint)) {
                    $this->session->set(self::PREVIEW_KEY, $fingerprint);

                    return $this->render([
                        'pageTitle' => 'Create table · Studio',
                        'mode' => 'create',
                        'tableName' => $tableName,
                        'columns' => $columns,
                        'tableEngines' => $tableEngines,
                        'tableCollations' => $tableCollations,
                        'selectedTableEngine' => $engine,
                        'selectedTableCollation' => $collation,
                        'unavailableTableEngine' => $unavailableTableEngine,
                        'unavailableTableCollation' => $unavailableTableCollation,
                        'previewSql' => $preview,
                        'previewFingerprint' => $fingerprint,
                        'formError' => 'The SQL changed or the preview expired. Review this preview, then confirm again.',
                        'actionUrl' => $this->router->route('studio.schema.create'),
                        'cancelUrl' => $this->router->route('studio.index'),
                    ]);
                }
                $this->session->remove(self::PREVIEW_KEY);
                (new Schema($database, $grammar))->create(
                    $tableName,
                    function (Blueprint $target) use ($columns, $engine, $collation): Blueprint {
                        $this->fillBlueprint($target, $columns, false);
                        if ($engine !== '') {
                            $target->engine($engine);
                        }
                        if ($collation !== '') {
                            $target->collation($collation);
                        }

                        return $target;
                    },
                );
                $primaryCount = count(array_filter(
                    $columns,
                    static fn(array $column): bool => !empty($column['primary']),
                ));
                $this->session->setFlash(self::FLASH_SUCCESS, sprintf(
                    'Table "%s" created · %d columns · %d primary-key column%s.',
                    $tableName,
                    count($columns),
                    $primaryCount,
                    $primaryCount === 1 ? '' : 's',
                ));

                return new RedirectResponse($this->router->route('studio.index'));
            }

            $this->session->set(self::PREVIEW_KEY, $fingerprint);
            return $this->render([
                'pageTitle' => 'Create table · Studio',
                'mode' => 'create',
                'tableName' => $tableName,
                'columns' => $columns,
                'tableEngines' => $tableEngines,
                'tableCollations' => $tableCollations,
                'selectedTableEngine' => $engine,
                'selectedTableCollation' => $collation,
                'unavailableTableEngine' => $unavailableTableEngine,
                'unavailableTableCollation' => $unavailableTableCollation,
                'previewSql' => $preview,
                'previewFingerprint' => $fingerprint,
                'formError' => '',
                'actionUrl' => $this->router->route('studio.schema.create'),
                'cancelUrl' => $this->router->route('studio.index'),
            ]);
        } catch (InvalidArgumentException | DatabaseException | SchemaException $exception) {
            $this->session->remove(self::PREVIEW_KEY);
            return $this->render([
                'pageTitle' => 'Create table · Studio',
                'mode' => 'create',
                'tableName' => $tableName,
                'columns' => $columns !== [] ? $columns : [$this->columnRow(0, [
                    'name' => 'id',
                    'type' => 'integer',
                    'autoIncrement' => true,
                ])],
                'tableEngines' => $tableEngines,
                'tableCollations' => $tableCollations,
                'selectedTableEngine' => $engine,
                'selectedTableCollation' => $collation,
                'unavailableTableEngine' => $unavailableTableEngine,
                'unavailableTableCollation' => $unavailableTableCollation,
                'previewSql' => [],
                'previewFingerprint' => '',
                'formError' => $exception->getMessage(),
                'actionUrl' => $this->router->route('studio.schema.create'),
                'cancelUrl' => $this->router->route('studio.index'),
            ]);
        }
    }

    public function addColumnsForm(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $this->assertTableExists($table);

        $sourceColumn = $request->getQueryParams()->getString('edit');
        $editingColumn = $sourceColumn !== '';
        $columns = [$this->columnRow(0, ['type' => 'string', 'nullable' => true])];
        if ($editingColumn) {
            $info = $this->connections->inspector()->inspectTable($table);
            if (!$info->hasColumn($sourceColumn)) {
                throw new NotFoundException('The selected column does not exist in this Studio table.');
            }
            $column = $info->column($sourceColumn);
            if (!$this->isColumnEditable($column, $info->primaryKey)) {
                $this->session->setFlash(self::FLASH_ERROR, 'This column has properties Studio cannot safely alter.');
                return new RedirectResponse($this->router->route('studio.index'));
            }
            $columns = [$this->columnRow(0, [
                'name' => $column->name,
                'type' => $this->columnTypeForInfo($column),
                'values' => implode("\n", $column->allowedValues()),
                'length' => $column->length ?? 255,
                'precision' => $column->precision ?? 10,
                'scale' => $column->scale ?? 2,
                'nullable' => $column->nullable,
                'unsigned' => $column->unsigned,
                'defaultAction' => 'keep',
                'currentDefault' => $column->defaultValue ?? '',
                'hasDefault' => $column->defaultValue !== null,
            ])];
        }

        return $this->render([
            'pageTitle' => ($editingColumn ? 'Edit column · ' : 'Add columns · ') . $table,
            'mode' => $editingColumn ? 'edit' : 'alter',
            'tableName' => $table,
            'columns' => $columns,
            'sourceColumn' => $sourceColumn,
            'previewSql' => [],
            'previewFingerprint' => '',
            'formError' => '',
            'actionUrl' => $this->router->route('studio.schema.alter', ['table' => $table]),
            'cancelUrl' => $this->router->route('studio.index'),
        ]);
    }

    public function addColumns(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $this->assertCsrfToken($request);

        $post = $request->getPostParams();
        $columns = [];
        $intent = $post->getString('intent');
        $sourceColumn = $post->getString('sourceColumn');
        $editingColumn = $sourceColumn !== '';
        $originalDefinition = null;
        $defaultAction = $editingColumn ? $post->getString('defaultAction') : '';

        try {
            $columns = $this->columnRows($post->getArray('columns'));
            $this->assertTableExists($table);
            if (!in_array($intent, ['preview', 'create'], true)) {
                throw new InvalidArgumentException('Choose to preview or apply the schema change.');
            }
            if ($editingColumn) {
                if (!in_array($defaultAction, ['keep', 'set', 'remove'], true)) {
                    throw new InvalidArgumentException('Choose to keep, set, or remove the column default.');
                }
                if (count($columns) !== 1) {
                    throw new InvalidArgumentException('Edit exactly one existing column at a time.');
                }
                $info = $this->connections->inspector()->inspectTable($table);
                if (!$info->hasColumn($sourceColumn)) {
                    throw new InvalidArgumentException('The selected column no longer exists.');
                }
                $current = $info->column($sourceColumn);
                if (!$this->isColumnEditable($current, $info->primaryKey)) {
                    throw new InvalidArgumentException('This column has properties Studio cannot safely alter.');
                }
                $currentType = $this->columnTypeForInfo($current);
                $requestedType = (string) ($columns[0]['type'] ?? '');
                if ($this->databaseDriver() !== 'mysql'
                    && (in_array($currentType, ['enum', 'set'], true)
                        || in_array($requestedType, ['enum', 'set'], true))
                    && ($requestedType !== $currentType
                        || $this->allowedValues($columns[0]) !== $current->allowedValues())) {
                    throw new InvalidArgumentException(
                        'Changing enum or set choices on this database requires a migration; Studio can still rename the column.'
                    );
                }
                $columns[0]['currentDefault'] = $current->defaultValue ?? '';
                $columns[0]['hasDefault'] = $current->defaultValue !== null;
                $this->assertSupportedColumnChange($current, $columns[0], $defaultAction);
                $originalRow = $this->columnRow(0, [
                    'name' => $current->name,
                    'type' => $this->columnTypeForInfo($current),
                    'values' => implode("\n", $current->allowedValues()),
                    'length' => $current->length ?? 255,
                    'precision' => $current->precision ?? 10,
                    'scale' => $current->scale ?? 2,
                    'nullable' => $current->nullable,
                    'unsigned' => $current->unsigned,
                    'default' => $current->defaultValue ?? '',
                    'defaultAction' => $current->defaultValue === null ? 'remove' : 'set',
                ]);
                $originalDefinition = $this->blueprint($table, [$originalRow], true)->getColumns()[0];
                $columns[0]['defaultAction'] = $defaultAction;
                if ($defaultAction === 'keep') {
                    $columns[0]['default'] = $current->defaultValue ?? '';
                }
                $definitionBlueprint = $this->blueprint($table, $columns, true);
                $changedDefinition = $definitionBlueprint->getColumns()[0];
                if ($defaultAction === 'keep' && $current->defaultValue !== null) {
                    $changedDefinition->default($current->defaultValue);
                }
                $blueprint = new Blueprint($table);
                $blueprint->changeColumn(
                    $originalDefinition,
                    $changedDefinition,
                    preserveDefault: $defaultAction === 'keep',
                );
            } else {
                $blueprint = $this->blueprint($table, $columns, true);
            }
            $database = $this->connections->database();
            $grammar = SchemaGrammarFactory::forDatabase($database);
            $preview = $grammar->compileAlter($blueprint);
            if ($preview === []) {
                throw new InvalidArgumentException('Add at least one column.');
            }
            $operation = $editingColumn ? 'change-column:' . $sourceColumn : 'alter';
            $fingerprint = $this->fingerprint($operation, $table, $preview);
            $mode = $editingColumn ? 'edit' : 'alter';
            $pageTitle = ($editingColumn ? 'Edit column · ' : 'Add columns · ') . $table;

            if ($intent === 'create') {
                if (!$this->hasConfirmedPreview($request, $fingerprint)) {
                    $this->session->set(self::PREVIEW_KEY, $fingerprint);

                    return $this->render([
                        'pageTitle' => $pageTitle,
                        'mode' => $mode,
                        'tableName' => $table,
                        'columns' => $columns,
                        'sourceColumn' => $sourceColumn,
                        'previewSql' => $preview,
                        'previewFingerprint' => $fingerprint,
                        'formError' => 'The SQL changed or the preview expired. Review this preview, then confirm again.',
                        'actionUrl' => $this->router->route('studio.schema.alter', ['table' => $table]),
                        'cancelUrl' => $this->router->route('studio.index'),
                    ]);
                }
                $this->session->remove(self::PREVIEW_KEY);
                $existingRows = $this->rowCount($database, $table);
                (new Schema($database, $grammar))->table($table, function (Blueprint $target) use ($editingColumn, $originalDefinition, $blueprint, $columns): Blueprint {
                    if ($editingColumn) {
                        if ($originalDefinition === null) {
                            throw new InvalidArgumentException('The original column definition is no longer available.');
                        }
                        $change = $blueprint->getChangedColumns()[0];
                        $target->changeColumn($originalDefinition, $change->column, $change->preserveDefault);
                    } else {
                        $this->fillBlueprint($target, $columns, true);
                    }
                    return $target;
                });
                $this->session->setFlash(
                    self::FLASH_SUCCESS,
                    $editingColumn
                        ? sprintf(
                            '1 column updated in "%s"; %d existing row%s were retained.',
                            $table,
                            $existingRows,
                            $existingRows === 1 ? '' : 's',
                        )
                        : sprintf(
                            '%d column%s added to "%s"; %d existing row%s now include them.',
                            count($blueprint->getColumns()),
                            count($blueprint->getColumns()) === 1 ? '' : 's',
                            $table,
                            $existingRows,
                            $existingRows === 1 ? '' : 's',
                        ),
                );

                return new RedirectResponse($this->router->route('studio.index'));
            }

            $this->session->set(self::PREVIEW_KEY, $fingerprint);
            return $this->render([
                'pageTitle' => $pageTitle,
                'mode' => $mode,
                'tableName' => $table,
                'columns' => $columns,
                'sourceColumn' => $sourceColumn,
                'previewSql' => $preview,
                'previewFingerprint' => $fingerprint,
                'formError' => '',
                'actionUrl' => $this->router->route('studio.schema.alter', ['table' => $table]),
                'cancelUrl' => $this->router->route('studio.index'),
            ]);
        } catch (InvalidArgumentException | DatabaseException | SchemaException $exception) {
            $this->session->remove(self::PREVIEW_KEY);
            return $this->render([
                'pageTitle' => ($editingColumn ? 'Edit column · ' : 'Add columns · ') . $table,
                'mode' => $editingColumn ? 'edit' : 'alter',
                'tableName' => $table,
                'columns' => $columns !== [] ? $columns : [$this->columnRow(0)],
                'sourceColumn' => $sourceColumn,
                'previewSql' => [],
                'previewFingerprint' => '',
                'formError' => $exception->getMessage(),
                'actionUrl' => $this->router->route('studio.schema.alter', ['table' => $table]),
                'cancelUrl' => $this->router->route('studio.index'),
            ]);
        }
    }

    private function columnTypeForInfo(ColumnInfo $column): string
    {
        if ($column->multipleChoice) {
            return 'set';
        }
        if ($column->allowedValues() !== []) {
            return 'enum';
        }

        return match ($column->logicalType) {
            LogicalType::Int => 'integer',
            LogicalType::BigInt => 'bigInteger',
            LogicalType::Decimal => 'decimal',
            LogicalType::Bool => 'boolean',
            LogicalType::String => 'string',
            LogicalType::Text => 'text',
            LogicalType::Date => 'date',
            LogicalType::DateTime => 'dateTime',
            LogicalType::Binary => 'binary',
            LogicalType::Json => 'json',
            default => throw new InvalidArgumentException(sprintf(
                'Column type "%s" is not supported by Studio column editing.',
                $column->nativeType,
            )),
        };
    }

    /** @param list<string> $primaryKey */
    private function isColumnEditable(ColumnInfo $column, array $primaryKey): bool
    {
        if ($column->autoIncrement || in_array($column->name, $primaryKey, true)) {
            return false;
        }

        try {
            $this->columnTypeForInfo($column);
        } catch (InvalidArgumentException) {
            return false;
        }

        if ($this->databaseDriver() === 'mysql'
            && $column->defaultValue !== null
            && preg_match('/\(|\bCURRENT_(?:TIMESTAMP|DATE|TIME)\b|\bNOW\b/i', $column->defaultValue) === 1) {
            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $changes */
    private function assertSupportedColumnChange(
        ColumnInfo $current,
        array $changes,
        string $defaultAction,
    ): void
    {
        if ($this->databaseDriver() !== 'sqlite') {
            return;
        }

        $unchanged = ($changes['type'] ?? '') === $this->columnTypeForInfo($current)
            && (string) ($changes['length'] ?? '') === (string) ($current->length ?? 255)
            && (string) ($changes['precision'] ?? '') === (string) ($current->precision ?? 10)
            && (string) ($changes['scale'] ?? '') === (string) ($current->scale ?? 2)
            && !empty($changes['nullable']) === $current->nullable
            && $defaultAction === 'keep';

        if (!$unchanged) {
            throw new InvalidArgumentException(
                'SQLite cannot natively alter a column type, nullability, or default. Only renaming is available; no table rebuild will be attempted.'
            );
        }
        if ((string) ($changes['name'] ?? '') === $current->name) {
            throw new InvalidArgumentException('Choose a different column name to rename it.');
        }
    }

    public function dropTable(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $this->assertCsrfToken($request);

        try {
            $this->assertTableExists($table);
            if ($request->getPostParams()->getString('confirmation') !== $table) {
                throw new InvalidArgumentException('The confirmation must exactly match the table name.');
            }

            $database = $this->connections->database();
            $grammar = SchemaGrammarFactory::forDatabase($database);
            $tableInfo = $this->connections->inspector()->inspectTable($table);
            $rowsDeleted = $this->rowCount($database, $table);
            (new Schema($database, $grammar))->drop($table);
            $this->session->setFlash(self::FLASH_SUCCESS, sprintf(
                '1 table, %d column%s, and %d row%s deleted from "%s".',
                count($tableInfo->columns),
                count($tableInfo->columns) === 1 ? '' : 's',
                $rowsDeleted,
                $rowsDeleted === 1 ? '' : 's',
                $table,
            ));
        } catch (InvalidArgumentException | DatabaseException | SchemaException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }

        return new RedirectResponse($this->router->route('studio.index'));
    }

    public function tableDesigner(string $table): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $this->assertTableExists($table);

        return $this->renderDesigner($table);
    }

    public function mutateDesigner(string $table, RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        if (!$this->connections->hasProfile()) {
            return new RedirectResponse($this->router->route('studio.connections'));
        }
        $this->assertCsrfToken($request);
        $post = $request->getPostParams();
        $operation = $post->getString('operation');
        $intent = $post->getString('intent');

        try {
            $pendingKey = 'studio.schema.designer.pending';
            $values = [
                'column' => $post->getString('column'),
                'columns' => $post->getArray('columns'),
                'primaryColumns' => $post->getArray('primaryColumns'),
                'indexName' => $post->getString('indexName'),
                'constraintName' => $post->getString('constraintName'),
                'unique' => $post->getBoolean('unique'),
                'reference' => $post->getString('reference'),
                'referencedTable' => $post->getString('referencedTable'),
                'referencedColumn' => $post->getString('referencedColumn'),
                'onDelete' => $post->getString('onDelete', 'RESTRICT'),
                'onUpdate' => $post->getString('onUpdate', 'RESTRICT'),
            ];
            if ($intent === 'apply') {
                $pending = $this->session->get($pendingKey);
                if (!is_array($pending) || ($pending['operation'] ?? '') !== $operation
                    || ($pending['table'] ?? '') !== $table
                    || !is_array($pending['values'] ?? null)
                    || !is_string($pending['fingerprint'] ?? null)
                    || !hash_equals($pending['fingerprint'], $post->getString('previewFingerprint'))) {
                    throw new InvalidArgumentException('The preview expired. Preview the change again before applying it.');
                }
                $values = $pending['values'];
            }
            $this->assertTableExists($table);
            if (!in_array($operation, ['drop-column', 'add-index', 'add-foreign', 'drop-index', 'drop-foreign', 'set-primary'], true)
                || !in_array($intent, ['preview', 'apply'], true)) {
                throw new InvalidArgumentException('Choose a supported table design operation.');
            }
            $schema = $this->connections->inspector();
            $info = $schema->inspectTable($table);
            $database = $this->connections->database();
            $grammar = SchemaGrammarFactory::forDatabase($database);
            $direct = in_array($operation, ['drop-index', 'drop-foreign', 'set-primary'], true);
            $blueprint = $direct ? null : $this->designerBlueprint($table, $operation, $values, $info);
            $preview = $direct
                ? [$this->designerDirectSql($database, $table, $operation, $values, $info)]
                : $grammar->compileAlter($blueprint);
            if ($preview === []) {
                throw new InvalidArgumentException('This operation does not produce a schema change.');
            }
            $fingerprint = $this->fingerprint('designer:' . $operation, $table, $preview);

            if ($intent === 'apply') {
                if (!$this->hasConfirmedPreview($request, $fingerprint)) {
                    $this->session->set(self::PREVIEW_KEY, $fingerprint);
                    $this->session->set($pendingKey, ['operation' => $operation, 'table' => $table, 'values' => $values, 'fingerprint' => $fingerprint]);
                    return $this->renderDesigner($table, $preview, $fingerprint, $operation,
                        'The SQL changed or the preview expired. Review the preview and confirm again.');
                }
                $this->session->remove(self::PREVIEW_KEY);
                $this->session->remove($pendingKey);
                if ($direct) {
                    $database->execute($preview[0]);
                } else {
                    (new Schema($database, $grammar))->table($table, function (Blueprint $target) use ($blueprint): void {
                        $this->copyDesignerOperation($target, $blueprint);
                    });
                }
                $this->session->setFlash(self::FLASH_SUCCESS, sprintf('Schema updated for "%s".', $table));
                return new RedirectResponse($this->router->route('studio.schema.designer', ['table' => $table]));
            }

            $this->session->set(self::PREVIEW_KEY, $fingerprint);
            $this->session->set($pendingKey, ['operation' => $operation, 'table' => $table, 'values' => $values, 'fingerprint' => $fingerprint]);
            return $this->renderDesigner($table, $preview, $fingerprint, $operation);
        } catch (\Throwable $exception) {
            $this->session->remove(self::PREVIEW_KEY);
            $this->session->remove('studio.schema.designer.pending');
            return $this->renderDesigner($table, [], '', '', $exception->getMessage());
        }
    }

    private function designerBlueprint(string $table, string $operation, array $values, \Zara\Studio\Schema\Dto\TableInfo $info): Blueprint
    {
        $blueprint = new Blueprint($table);
        if ($operation === 'drop-column') {
            $column = (string) ($values['column'] ?? '');
            if (!$info->hasColumn($column)) {
                throw new InvalidArgumentException('Choose an existing column to remove.');
            }
            if (count($info->columns) < 2) {
                throw new InvalidArgumentException('A table must keep at least one column.');
            }
            if (in_array($column, $info->primaryKey, true)) {
                throw new InvalidArgumentException('Remove or change the primary key before removing one of its columns.');
            }
            foreach ($info->foreignKeys as $foreignKey) {
                if (in_array($column, $foreignKey->columns, true)) {
                    throw new InvalidArgumentException('Remove the foreign-key constraint before removing this column.');
                }
            }
            foreach ($info->indexes as $index) {
                if (in_array($column, $index->columns, true)) {
                    throw new InvalidArgumentException(sprintf('Remove or change index "%s" before removing this column.', $index->name));
                }
            }
            $blueprint->dropColumn($column);
            return $blueprint;
        }

        if ($operation === 'add-index') {
            $columns = array_values(array_unique(array_filter($values['columns'] ?? [], 'is_string')));
            if ($columns === []) {
                throw new InvalidArgumentException('Choose at least one column for the index.');
            }
            foreach ($columns as $column) {
                if (!$info->hasColumn($column)) {
                    throw new InvalidArgumentException('The index contains an unknown column.');
                }
            }
            $name = trim((string) ($values['indexName'] ?? ''));
            $name = $name === '' ? null : $name;
            if (!empty($values['unique'])) {
                $blueprint->uniqueIndex($columns, $name);
            } else {
                $blueprint->index($columns, $name);
            }
            return $blueprint;
        }

        if ($this->databaseDriver() === 'sqlite') {
            throw new InvalidArgumentException('SQLite cannot add a foreign key to an existing table. Declare it when creating the table.');
        }
        $column = (string) ($values['column'] ?? '');
        $referencedTable = (string) ($values['referencedTable'] ?? '');
        $referencedColumn = (string) ($values['referencedColumn'] ?? '');
        if (isset($values['reference']) && is_string($values['reference'])) {
            [$referencedTable, $referencedColumn] = array_pad(explode('.', $values['reference'], 2), 2, '');
        }
        if (!$info->hasColumn($column) || !$this->connections->inspector()->hasTable($referencedTable)) {
            throw new InvalidArgumentException('Choose an existing source column and referenced table.');
        }
        $referencedInfo = $this->connections->inspector()->inspectTable($referencedTable);
        if (!$referencedInfo->hasColumn($referencedColumn)) {
            throw new InvalidArgumentException('Choose an existing referenced column.');
        }
        $referencedIsUnique = in_array($referencedColumn, $referencedInfo->primaryKey, true);
        foreach ($referencedInfo->indexes as $index) {
            $referencedIsUnique = $referencedIsUnique || ($index->unique && $index->columns === [$referencedColumn]);
        }
        if (!$referencedIsUnique) {
            throw new InvalidArgumentException('A foreign key must reference a primary-key or unique column.');
        }
        if ((strtoupper((string) ($values['onDelete'] ?? 'RESTRICT')) === 'SET NULL'
                || strtoupper((string) ($values['onUpdate'] ?? 'RESTRICT')) === 'SET NULL')
            && !$info->column($column)->nullable) {
            throw new InvalidArgumentException('SET NULL requires a nullable source column.');
        }
        $blueprint->foreign(
            $column,
            $referencedTable,
            $referencedColumn,
            (string) ($values['onDelete'] ?? 'RESTRICT'),
            (string) ($values['onUpdate'] ?? 'RESTRICT'),
        );
        return $blueprint;
    }

    private function designerDirectSql(\Zara\Database\DatabaseInterface $database, string $table, string $operation, array $values, \Zara\Studio\Schema\Dto\TableInfo $info): string
    {
        $driver = $this->databaseDriver();
        $quote = fn (string $identifier): string => $database->quoteIdentifier($identifier);
        if ($operation === 'set-primary') {
            if ($info->primaryKey !== []) {
                throw new InvalidArgumentException('This table already has a primary key.');
            }
            if ($driver === 'sqlite') {
                throw new InvalidArgumentException('SQLite cannot add a primary key to an existing table without rebuilding it. Define it when creating the table.');
            }
            $columns = array_values(array_unique(array_filter($values['primaryColumns'] ?? [], 'is_string')));
            if ($columns === []) {
                throw new InvalidArgumentException('Choose at least one primary-key column.');
            }
            foreach ($columns as $column) {
                if (!$info->hasColumn($column)) {
                    throw new InvalidArgumentException('The primary key includes an unknown column.');
                }
            }
            return 'ALTER TABLE ' . $quote($table) . ' ADD PRIMARY KEY (' . implode(', ', array_map($quote, $columns)) . ')';
        }
        if ($operation === 'drop-index') {
            $name = (string) ($values['indexName'] ?? '');
            $index = null;
            foreach ($info->indexes as $candidate) {
                if ($candidate->name === $name) {
                    $index = $candidate;
                    break;
                }
            }
            if ($index === null || $index->primary) {
                throw new InvalidArgumentException('Choose an existing non-primary index to remove.');
            }
            if ($driver === 'mysql') {
                return 'ALTER TABLE ' . $quote($table) . ' DROP INDEX ' . $quote($name);
            }
            $qualifiedName = $driver === 'postgres' && $info->schema !== null
                ? $quote($info->schema) . '.' . $quote($name)
                : $quote($name);
            return 'DROP INDEX ' . $qualifiedName;
        }

        if ($driver === 'sqlite') {
            throw new InvalidArgumentException('SQLite cannot drop a foreign-key constraint without rebuilding the table.');
        }
        $name = (string) ($values['constraintName'] ?? '');
        $exists = false;
        foreach ($info->foreignKeys as $foreignKey) {
            $exists = $exists || $foreignKey->name === $name;
        }
        if (!$exists) {
            throw new InvalidArgumentException('Choose an existing foreign-key constraint.');
        }
        return $driver === 'mysql'
            ? 'ALTER TABLE ' . $quote($table) . ' DROP FOREIGN KEY ' . $quote($name)
            : 'ALTER TABLE ' . $quote($table) . ' DROP CONSTRAINT ' . $quote($name);
    }

    private function copyDesignerOperation(Blueprint $target, Blueprint $source): void
    {
        foreach ($source->getDroppedColumns() as $column) {
            $target->dropColumn($column);
        }
        foreach ($source->getIndexes() as $index) {
            $index->unique
                ? $target->uniqueIndex($index->columns, $index->name)
                : $target->index($index->columns, $index->name);
        }
        foreach ($source->getForeignKeys() as $foreignKey) {
            $target->foreign($foreignKey->column, $foreignKey->referencedTable, $foreignKey->referencedColumn, $foreignKey->onDelete, $foreignKey->onUpdate);
        }
    }

    /** @param list<string> $preview */
    private function renderDesigner(string $table, array $preview = [], string $fingerprint = '', string $operation = '', string $error = ''): ResponseInterface
    {
        $schema = $this->connections->inspector();
        $info = $schema->inspectTable($table);
        $tables = $schema->listTables();
        $tableColumns = [];
        foreach ($tables as $tableName) {
            $tableColumns[$tableName] = array_map(static fn ($column): string => $column->name, $schema->inspectTable($tableName)->columns);
        }
        $foreignKeys = array_map(static fn ($key): array => [
            'name' => $key->name,
            'column' => implode(', ', $key->columns),
            'referencedTable' => $key->referencedTable,
            'referencedColumn' => implode(', ', $key->referencedColumns),
            'onDelete' => $key->onDelete ?? 'RESTRICT',
            'onUpdate' => $key->onUpdate ?? 'RESTRICT',
        ], $info->foreignKeys);
        $indexes = array_map(static fn ($index): array => [
            'name' => $index->name,
            'columns' => implode(', ', $index->columns),
            'unique' => $index->unique,
            'primary' => $index->primary,
        ], $info->indexes);
        $pending = $this->session->get('studio.schema.designer.pending');
        $previewColumn = is_array($pending) && ($pending['operation'] ?? '') === 'drop-column'
            ? (string) (($pending['values']['column'] ?? ''))
            : '';
        $previewName = is_array($pending)
            ? (string) (($pending['values']['indexName'] ?? $pending['values']['constraintName'] ?? ''))
            : '';
        $columns = array_map(function ($column) use ($info, $foreignKeys): array {
            $indexes = [];
            foreach ($info->indexes as $index) {
                if (in_array($column->name, $index->columns, true)) {
                    $indexes[] = $index->name;
                }
            }
            return [
                'name' => $column->name,
                'type' => $column->nativeType,
                'nullable' => $column->nullable,
                'primary' => in_array($column->name, $info->primaryKey, true),
                'foreign' => array_values(array_filter($foreignKeys, static fn ($key): bool => in_array($column->name, explode(', ', $key['column']), true))),
                'indexes' => $indexes,
                'editable' => $this->isColumnEditable($column, $info->primaryKey),
            ];
        }, $info->columns);
        return $this->view->render('studio/table-designer', [
            'activePage' => 'schema-designer', 'pageTitle' => 'Table designer · ' . $table,
            'tableName' => $table, 'columns' => $columns, 'indexes' => $indexes,
            'foreignKeys' => $foreignKeys, 'tables' => $tables, 'tableColumns' => $tableColumns, 'previewSql' => $preview,
            'previewFingerprint' => $fingerprint, 'previewOperation' => $operation, 'formError' => $error,
            'previewColumn' => $previewColumn,
            'previewName' => $previewName,
            'canAddForeignKey' => $this->databaseDriver() !== 'sqlite',
            'canSetPrimaryKey' => $this->databaseDriver() !== 'sqlite' && $info->primaryKey === [],
            'indexUrl' => $this->router->route('studio.index'),
            'designerUrl' => $this->router->route('studio.schema.designer', ['table' => $table]),
            'mutateUrl' => $this->router->route('studio.schema.designer.mutate', ['table' => $table]),
            'addColumnUrl' => $this->router->route('studio.schema.alter_form', ['table' => $table]),
            'diagramUrl' => '/studio/diagram', 'connectionsUrl' => $this->router->route('studio.connections'),
            'signedIn' => true, 'activeConnection' => $this->connections->displayProfile() ?? [],
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form'),
            'commandsUrl' => $this->router->route('studio.commands'), 'queriesUrl' => $this->router->route('studio.queries'),
            'logoutUrl' => $this->router->route('studio.logout'), 'csrfFieldName' => $this->csrf->getFieldName(),
            'csrfToken' => $this->csrf->getToken(), 'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''),
            'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
        ])->withHeader('Cache-Control', 'no-store, private')->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Frame-Options', 'DENY')->withHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(array $data): ResponseInterface
    {
        $referenceOptions = [];
        if ($this->connections->hasProfile()) {
            try {
                $inspector = $this->connections->inspector();
                foreach ($inspector->listTables() as $referenceTable) {
                    foreach ($inspector->inspectTable($referenceTable)->columns as $referenceColumn) {
                        $referenceOptions[] = [
                            'value' => $referenceTable . '.' . $referenceColumn->name,
                            'label' => $referenceTable . '.' . $referenceColumn->name,
                        ];
                    }
                }
            } catch (\Throwable) {
                $referenceOptions = [];
            }
        }
        return $this->view->render('studio/schema-builder', $data + [
            'activePage' => 'schema-designer',
            'signedIn' => true,
            'indexUrl' => $this->router->route('studio.index'),
            'connectionsUrl' => $this->router->route('studio.connections'),
            'activeConnection' => $this->connections->displayProfile() ?? [],
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form'),
            'commandsUrl' => $this->router->route('studio.commands'),
            'queriesUrl' => $this->router->route('studio.queries'),
            'logoutUrl' => $this->router->route('studio.logout'),
            'csrfFieldName' => $this->csrf->getFieldName(),
            'csrfToken' => $this->csrf->getToken(),
            'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''),
            'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
            'databaseDriver' => $this->databaseDriver(),
            'supportsTableOptions' => $this->databaseDriver() === 'mysql',
            'columnTypes' => $this->columnTypeOptions($this->databaseDriver()),
            'referenceOptions' => $referenceOptions,
            'sourceColumn' => '',
        ])
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @param list<array<string, mixed>> $columns
     */
    private function blueprint(string $table, array $columns, bool $alter): Blueprint
    {
        $blueprint = new Blueprint($table);
        $this->fillBlueprint($blueprint, $columns, $alter);

        if ($blueprint->getColumns() === []) {
            throw new InvalidArgumentException('Add at least one column.');
        }

        return $blueprint;
    }

    /**
     * @param list<array<string, mixed>> $columns
     */
    private function fillBlueprint(Blueprint $blueprint, array $columns, bool $alter): Blueprint
    {
        $seen = [];
        $primaryColumns = [];
        $autoIncrementColumns = [];
        foreach ($columns as $index => $row) {
            $name = trim((string) ($row['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            if (isset($seen[$name])) {
                throw new InvalidArgumentException(sprintf('Column "%s" is declared more than once.', $name));
            }
            $seen[$name] = true;

            $type = (string) ($row['type'] ?? 'string');
            $autoIncrement = !empty($row['autoIncrement']);
            $unsigned = !empty($row['unsigned']);
            $primary = !$alter && !empty($row['primary']);
            if ($primary) {
                $primaryColumns[] = $name;
            }
            if ($autoIncrement) {
                $autoIncrementColumns[] = $name;
            }
            $driver = $this->databaseDriver();
            $supportedTypes = array_column($this->columnTypeOptions($driver), 'value');
            if (!in_array($type, $supportedTypes, true)) {
                throw new InvalidArgumentException(sprintf(
                    'Column type "%s" is not supported by the active %s connection.',
                    $type,
                    $driver,
                ));
            }
            if ($autoIncrement && !in_array($type, ['integer', 'bigInteger'], true)) {
                throw new InvalidArgumentException('Auto-increment is only available for integer columns.');
            }
            if ($autoIncrement && $driver === 'sqlite' && $type === 'bigInteger') {
                throw new InvalidArgumentException('SQLite auto-increment requires the Integer type, not Big integer.');
            }
            if ($unsigned && ($driver !== 'mysql' || !in_array($type, ['integer', 'bigInteger'], true))) {
                throw new InvalidArgumentException('Unsigned is only available for integer columns on MySQL.');
            }
            $definition = match ($type) {
                'string' => $blueprint->string($name, $this->boundedInt($row['length'] ?? 255, 'String length', 1, 65535)),
                'enum' => $blueprint->enum($name, $this->allowedValues($row)),
                'set' => $blueprint->set($name, $this->allowedValues($row)),
                'binary' => $blueprint->binary(
                    $name,
                    $driver === 'mysql'
                        ? $this->boundedInt($row['length'] ?? 255, 'Binary length', 1, 65535)
                        : 255,
                ),
                'blob' => $blueprint->blob($name),
                'text' => $blueprint->text($name),
                'integer' => $blueprint->integer($name),
                'bigInteger' => $blueprint->bigInteger($name),
                'boolean' => $blueprint->boolean($name),
                'decimal' => $blueprint->decimal(
                    $name,
                    $this->boundedInt($row['precision'] ?? 10, 'Decimal precision', 1, 65),
                    $this->boundedInt($row['scale'] ?? 2, 'Decimal scale', 0, 30),
                ),
                'dateTime' => $blueprint->dateTime($name),
                'date' => $blueprint->date($name),
                'json' => $blueprint->json($name),
                'geometry' => $blueprint->geometry($name),
                'geography' => $blueprint->geography($name),
                default => throw new InvalidArgumentException(sprintf('Unsupported column type "%s".', $type)),
            };

            if ($autoIncrement) {
                if ($alter) {
                    throw new InvalidArgumentException('Auto-increment cannot be added to an existing column through this operation.');
                }
                $definition->autoIncrement();
            }
            if ($unsigned) {
                $definition->unsigned();
            }
            if (!empty($row['nullable'])) {
                $definition->nullable();
            }
            $default = $row['default'] ?? '';
            if (($row['defaultAction'] ?? '') === 'set') {
                $definition->default(is_scalar($default) ? (string) $default : '');
            } elseif (!isset($row['defaultAction']) && is_scalar($default) && (string) $default !== '') {
                $definition->default((string) $default);
            }
            if (!empty($row['unique'])) {
                $definition->unique();
            }

            $reference = trim((string) ($row['reference'] ?? ''));
            if ($reference !== '') {
                [$referencedTable, $referencedColumn] = array_pad(explode('.', $reference, 2), 2, '');
                $inspector = $this->connections->inspector();
                if ($referencedTable === '' || $referencedColumn === '' || !$inspector->hasTable($referencedTable)) {
                    throw new InvalidArgumentException('Choose an existing table and column for the foreign key.');
                }
                $referencedInfo = $inspector->inspectTable($referencedTable);
                if (!$referencedInfo->hasColumn($referencedColumn)) {
                    throw new InvalidArgumentException('Choose an existing referenced column.');
                }
                $referencedIsUnique = in_array($referencedColumn, $referencedInfo->primaryKey, true);
                foreach ($referencedInfo->indexes as $index) {
                    $referencedIsUnique = $referencedIsUnique || ($index->unique && $index->columns === [$referencedColumn]);
                }
                if (!$referencedIsUnique) {
                    throw new InvalidArgumentException('A foreign key must reference a primary-key or unique column.');
                }
                $onDelete = (string) ($row['onDelete'] ?? 'RESTRICT');
                $onUpdate = (string) ($row['onUpdate'] ?? 'RESTRICT');
                if ((strtoupper($onDelete) === 'SET NULL' || strtoupper($onUpdate) === 'SET NULL') && empty($row['nullable'])) {
                    throw new InvalidArgumentException('SET NULL requires a nullable source column.');
                }
                $blueprint->foreign($name, $referencedTable, $referencedColumn, $onDelete, $onUpdate);
            }
        }

        if (!$alter) {
            if (count($autoIncrementColumns) > 1) {
                throw new InvalidArgumentException('A table can have only one auto-incrementing column.');
            }
            if ($autoIncrementColumns !== [] && !in_array($autoIncrementColumns[0], $primaryColumns, true)) {
                throw new InvalidArgumentException('An auto-incrementing column must be selected as a primary key.');
            }
            if (count($primaryColumns) > 1 && $autoIncrementColumns !== []) {
                throw new InvalidArgumentException('A composite primary key cannot include an auto-incrementing column.');
            }

            $tablePrimaryColumns = array_values(array_diff($primaryColumns, $autoIncrementColumns));
            if ($tablePrimaryColumns !== []) {
                $blueprint->primary($tablePrimaryColumns);
            }
        }

        return $blueprint;
    }

    /**
     * @param array<mixed> $rows
     * @return list<array<string, mixed>>
     */
    private function columnRows(array $rows): array
    {
        if (count($rows) > 100) {
            throw new InvalidArgumentException('A schema change can include at most 100 columns at a time.');
        }

        $columns = [];
        foreach (array_values($rows) as $index => $row) {
            if (is_array($row)) {
                $columns[] = $this->columnRow($index, $row);
            }
        }

        return $columns;
    }

    /**
     * @param array<string, mixed> $values
     * @return array<string, mixed>
     */
    private function columnRow(int $index, array $values = []): array
    {
        return [
            'index' => $index,
            'name' => $this->scalarString($values['name'] ?? null, ''),
            'type' => $this->scalarString($values['type'] ?? null, 'string'),
            'values' => $this->scalarString($values['values'] ?? null, ''),
            'length' => $this->scalarString($values['length'] ?? null, '255'),
            'precision' => $this->scalarString($values['precision'] ?? null, '10'),
            'scale' => $this->scalarString($values['scale'] ?? null, '2'),
            'nullable' => !empty($values['nullable']),
            'unsigned' => in_array($values['unsigned'] ?? null, [true, 1, '1'], true),
            'autoIncrement' => in_array($values['autoIncrement'] ?? null, [true, 1, '1'], true),
            'primary' => in_array($values['primary'] ?? null, [true, 1, '1'], true),
            'default' => $this->scalarString($values['default'] ?? null, ''),
            'defaultAction' => $this->scalarString($values['defaultAction'] ?? null, ''),
            'currentDefault' => $this->scalarString($values['currentDefault'] ?? null, ''),
            'hasDefault' => !empty($values['hasDefault']),
            'unique' => !empty($values['unique']),
            'reference' => $this->scalarString($values['reference'] ?? null, ''),
            'onDelete' => $this->scalarString($values['onDelete'] ?? null, 'RESTRICT'),
            'onUpdate' => $this->scalarString($values['onUpdate'] ?? null, 'RESTRICT'),
        ];
    }

    private function scalarString(mixed $value, string $default): string
    {
        return is_scalar($value) ? (string) $value : $default;
    }

    /**
     * @param array<string, mixed> $row
     * @return list<string>
     */
    private function allowedValues(array $row): array
    {
        $text = $this->scalarString($row['values'] ?? null, '');
        $values = array_values(array_filter(
            explode("\n", str_replace("\r", '', $text)),
            static fn(string $value): bool => $value !== '',
        ));
        if ($values === []) {
            throw new InvalidArgumentException('Enter at least one allowed value, one per line.');
        }

        return $values;
    }

    private function boundedInt(mixed $value, string $label, int $min, int $max): int
    {
        $text = (string) $value;
        if (preg_match('/^[0-9]+$/D', $text) !== 1) {
            throw new InvalidArgumentException(sprintf('%s must be an integer.', $label));
        }
        $number = (int) $text;
        if ($number < $min || $number > $max) {
            throw new InvalidArgumentException(sprintf('%s must be between %d and %d.', $label, $min, $max));
        }

        return $number;
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function columnTypeOptions(string $driver): array
    {
        $options = [
            ['value' => 'string', 'label' => 'String'],
            ['value' => 'enum', 'label' => 'Enum (single choice)'],
            ['value' => 'set', 'label' => 'Set (multiple choices)'],
            ['value' => 'text', 'label' => 'Text'],
            ['value' => 'integer', 'label' => 'Integer'],
            ['value' => 'bigInteger', 'label' => 'Big integer'],
            ['value' => 'boolean', 'label' => 'Boolean'],
            ['value' => 'decimal', 'label' => 'Decimal'],
            ['value' => 'dateTime', 'label' => 'Date/time'],
            ['value' => 'date', 'label' => 'Date'],
            ['value' => 'json', 'label' => 'JSON'],
            ['value' => 'binary', 'label' => match ($driver) {
                'mysql' => 'Binary (variable length)',
                'postgres' => 'Binary (BYTEA)',
                default => 'Binary (BLOB)',
            }],
            ['value' => 'blob', 'label' => 'Blob'],
        ];

        if ($driver === 'mysql') {
            $options[] = ['value' => 'geometry', 'label' => 'Geometry'];
        } elseif ($driver === 'postgres') {
            $options[] = ['value' => 'geometry', 'label' => 'Geometry (requires PostGIS)'];
            $options[] = ['value' => 'geography', 'label' => 'Geography (requires PostGIS)'];
        }

        return $options;
    }

    private function databaseDriver(): string
    {
        return $this->connections->profile()['driver'] ?? 'mysql';
    }

    /**
     * @param list<string> $statements
     */
    private function fingerprint(string $operation, string $table, array $statements): string
    {
        $profile = $this->connections->profile() ?? [];
        $connectionKey = hash('sha256', serialize($profile));

        return hash('sha256', $connectionKey . "\0" . $operation . "\0" . $table . "\0" . implode("\0", $statements));
    }

    private function hasConfirmedPreview(RequestInterface $request, string $fingerprint): bool
    {
        $stored = $this->session->get(self::PREVIEW_KEY, '');
        $submitted = $request->getPostParams()->getString('previewFingerprint');

        return is_string($stored)
            && hash_equals($fingerprint, $stored)
            && hash_equals($fingerprint, $submitted);
    }

    private function assertTableExists(string $table): void
    {
        if (!$this->connections->inspector()->hasTable($table)) {
            throw new NotFoundException('The selected table does not exist in this Studio connection.');
        }
    }

    private function rowCount(\Zara\Database\DatabaseInterface $database, string $table): int
    {
        $count = $database->fetchColumn('SELECT COUNT(*) FROM ' . $database->quoteIdentifier($table));
        if (is_int($count)) {
            return $count;
        }
        if (is_string($count) && preg_match('/^[0-9]+$/D', $count) === 1) {
            return (int) $count;
        }

        throw new InvalidArgumentException(sprintf('Could not determine the current row count for "%s".', $table));
    }

    private function assertCsrfToken(RequestInterface $request): void
    {
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }
    }
}
