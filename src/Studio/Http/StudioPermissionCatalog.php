<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

final class StudioPermissionCatalog
{
    /** @var array<string, string> */
    public const ALL = [
        'database.view' => 'View databases',
        'database.create' => 'Create databases',
        'database.delete' => 'Delete databases',
        'database.structure' => 'Modify database structures',
        'database.data.read' => 'Read database records',
        'database.data.write' => 'Modify database records',
        'database.query' => 'Run database queries',
        'database.backup' => 'Back up databases',
        'database.restore' => 'Restore databases',
        'database.users' => 'Manage database server users',
        'studio.accounts.manage' => 'Manage Studio administrator accounts',
        'environment.manage' => 'View and edit the project environment file',
    ];

    /** @return list<string> */
    public static function configured(): array
    {
        $raw = \Zara\Core\Config\Env::raw('STUDIO_PERMISSIONS');
        if ($raw === null || trim($raw) === '') return array_keys(self::ALL);
        return array_values(array_intersect(array_keys(self::ALL), array_map('trim', explode(',', $raw))));
    }
}
