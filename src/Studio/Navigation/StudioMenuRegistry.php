<?php

declare(strict_types=1);

namespace Zara\Studio\Navigation;

use InvalidArgumentException;
use Zara\Core\Routing\Interfaces\RouterInterface;

/** Registers and builds Studio's permission-filtered navigation tree. */
final class StudioMenuRegistry
{
    /** @var list<array{id:string,label:string,icon:string,items:list<array<string,mixed>>}> */
    private array $sections = [];
    /** @var array<string, true> */
    private array $ids = [];

    public function __construct(private readonly RouterInterface $router)
    {
        $this->registerSection('workspace', 'Workspace', '⌂', [
            $this->item('dashboard', 'Dashboard', 'studio.index', ['database.view'], ['overview']),
        ]);
        $this->registerSection('database', 'Database Manager', '▦', [
            $this->item('database.explorer', 'Database Explorer', 'studio.database_admin.index', ['database.view', 'database.create', 'database.delete'], ['databases']),
            $this->item('database.tables', 'Tables & Structures', 'studio.tables', ['database.view', 'database.structure'], ['tables']),
            $this->item('database.data', 'Data Browser', 'studio.data', ['database.data.read'], ['data-browser']),
            $this->item('database.designer', 'Schema Designer', 'studio.schema.create_form', ['database.structure'], ['schema-designer']),
            $this->item('database.queries', 'Query Manager', 'studio.queries', ['database.query'], ['queries']),
            $this->item('database.diagram', 'Schema Visualizer', 'studio.diagram', ['database.view'], ['diagram']),
            $this->item('database.users', 'Users & Permissions', 'studio.users', ['database.users'], ['users']),
        ]);
        $this->registerSection('developer-tools', 'Developer Tools', '⌘', [
            $this->item('tools.commands', 'Command Center', 'studio.commands', ['database.query'], ['commands']),
            $this->item('tools.migrations', 'Migrations', 'studio.migrations', ['database.view'], ['migrations']),
        ]);
        $this->registerSection('settings', 'Configuration', '⚙', [
            $this->item('settings.connection', 'Connection', 'studio.connections', ['database.view'], ['connection']),
            $this->item('settings.environment', 'Environment', 'studio.environment', ['environment.manage'], ['environment']),
            $this->item('settings.admins', 'Studio Administrators', 'studio.admins', ['studio.accounts.manage'], ['admins']),
        ]);
    }

    /** @param list<array<string, mixed>> $items */
    public function registerSection(string $id, string $label, string $icon, array $items): void
    {
        $this->assertNewId($id);
        if (trim($label) === '' || trim($icon) === '' || $items === []) {
            throw new InvalidArgumentException('Studio menu sections need an id, label, icon and at least one entry.');
        }
        $normalized = [];
        foreach ($items as $item) {
            if (!is_array($item)
                || !is_string($item['id'] ?? null)
                || !is_string($item['label'] ?? null)
                || !is_string($item['route'] ?? null)
                || !is_array($item['permissions'] ?? null)
                || !is_array($item['activePages'] ?? null)) {
                throw new InvalidArgumentException('Studio menu entries require an id, label, route, permissions and active pages.');
            }
            $this->assertNewId($item['id']);
            if ($item['permissions'] === []
                || array_filter($item['permissions'], 'is_string') !== $item['permissions']
                || array_filter($item['activePages'], 'is_string') !== $item['activePages']) {
                throw new InvalidArgumentException('Studio menu entries require string permission keys.');
            }
            if (isset($item['icon']) && !is_string($item['icon'])) {
                throw new InvalidArgumentException('Studio menu entry icons must be strings.');
            }
            $item['icon'] = trim((string) ($item['icon'] ?? '')) !== '' ? $item['icon'] : '›';
            $normalized[] = $item;
        }
        $this->sections[] = ['id' => $id, 'label' => $label, 'icon' => $icon, 'items' => $normalized];
    }

    /** @param list<string> $permissions @return list<array<string, mixed>> */
    public function navigation(string $activePage, array $permissions): array
    {
        $navigation = [];
        foreach ($this->sections as $section) {
            $items = [];
            foreach ($section['items'] as $item) {
                $href = $this->router->route($item['route']);
                if (array_intersect($item['permissions'], $permissions) === []) continue;
                $active = in_array($activePage, $item['activePages'], true);
                $items[] = [
                    'id' => $item['id'], 'label' => $item['label'], 'icon' => $item['icon'],
                    'href' => $href, 'active' => $active,
                    'activeClass' => $active ? 'is-current' : '',
                ];
            }
            if ($items === []) continue;
            $navigation[] = [
                'id' => $section['id'], 'label' => $section['label'], 'icon' => $section['icon'],
                'items' => $items,
                'expanded' => count(array_filter($items, static fn (array $item): bool => $item['active'])) > 0,
            ];
        }
        return $navigation;
    }

    /** @param list<string> $permissions @param list<string> $activePages @return array<string, mixed> */
    private function item(string $id, string $label, string $route, array $permissions, array $activePages): array
    {
        return compact('id', 'label', 'route', 'permissions', 'activePages');
    }

    private function assertNewId(string $id): void
    {
        if (preg_match('/^[a-z][a-z0-9.-]*$/D', $id) !== 1 || isset($this->ids[$id])) {
            throw new InvalidArgumentException(sprintf('Studio menu id "%s" is invalid or already registered.', $id));
        }
        $this->ids[$id] = true;
    }
}
