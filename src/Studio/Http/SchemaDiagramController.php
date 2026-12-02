<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\View\Interfaces\ViewInterface;

final class SchemaDiagramController
{
    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioConnectionManager $connections,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function index(): ResponseInterface
    {
        $this->gate->assertPermission('database.view');
        $profile = $this->connections->displayProfile() ?? [];
        $tables = [];
        $relations = [];
        if ($profile !== []) {
            $schema = $this->connections->inspector();
            foreach ($schema->listTables() as $name) {
                $info = $schema->inspectTable($name);
                $tables[] = [
                    'name' => $info->name,
                    'schema' => $info->schema,
                    'primaryKey' => $info->primaryKey,
                    'columns' => array_map(static function ($column) use ($info): array {
                        $foreignKeys = [];
                        foreach ($info->foreignKeys as $foreignKey) {
                            if (in_array($column->name, $foreignKey->columns, true)) {
                                $foreignKeys[] = $foreignKey->referencedTable . '.' . implode(', ', $foreignKey->referencedColumns);
                            }
                        }

                        return [
                            'name' => $column->name,
                            'type' => $column->nativeType,
                            'nullable' => $column->nullable,
                            'primary' => in_array($column->name, $info->primaryKey, true),
                            'foreign' => $foreignKeys,
                        ];
                    }, $info->columns),
                ];
                foreach ($info->foreignKeys as $foreignKey) {
                    if ($schema->hasTable($foreignKey->referencedTable)) {
                        $unique = false;
                        foreach ($info->indexes as $index) {
                            if ($index->unique && $index->columns === $foreignKey->columns) {
                                $unique = true;
                                break;
                            }
                        }
                        $required = true;
                        foreach ($foreignKey->columns as $columnName) {
                            $required = $required && !$info->column($columnName)->nullable;
                        }
                        $relations[] = [
                            'from' => $info->name,
                            'fromColumns' => $foreignKey->columns,
                            'to' => $foreignKey->referencedTable,
                            'toColumns' => $foreignKey->referencedColumns,
                            'name' => $foreignKey->name,
                            'cardinality' => ($unique ? ($required ? '1' : '0..1') : ($required ? 'N' : '0..N')) . ' : 1',
                            'onDelete' => $foreignKey->onDelete,
                            'onUpdate' => $foreignKey->onUpdate,
                        ];
                    }
                }
            }
        }

        return $this->view->render('studio/schema-diagram', [
            'activePage' => 'diagram',
            'pageTitle' => 'Schema diagram · Studio',
            'activeConnection' => $profile,
            'hasConnection' => $profile !== [],
            'schemaJson' => json_encode(['tables' => $tables, 'relations' => $relations], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_THROW_ON_ERROR),
            'connectionsUrl' => $this->router->route('studio.connections'),
            'indexUrl' => $this->router->route('studio.index'),
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form'),
            'commandsUrl' => $this->router->route('studio.commands'),
            'queriesUrl' => $this->router->route('studio.queries'),
            'diagramUrl' => $this->router->route('studio.diagram'),
            'logoutUrl' => $this->router->route('studio.logout'),
            'csrfFieldName' => $this->csrf->getFieldName(),
            'csrfToken' => $this->csrf->getToken(),
            'flashError' => $this->session->getFlash('studio.error', ''),
            'flashSuccess' => $this->session->getFlash('studio.success', ''),
            'signedIn' => true,
        ])->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
