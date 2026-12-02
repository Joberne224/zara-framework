<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Error\HttpException\NotFoundException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\ParameterBag;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Exception\UnknownTableException;
use Zara\Studio\Schema\Dto\TableInfo;
use Zara\View\Interfaces\ViewInterface;

trait StudioControllerSupport
{
    private const FLASH_SUCCESS = 'studio.success';
    private const FLASH_ERROR = 'studio.error';

    // -------------------------------------------------------------------------

    private function tableInfo(string $table): TableInfo
    {
        $inspector = $this->connections->inspector();
        if (!$inspector->hasTable($table)) {
            // A 404, not a 403: Studio never confirms that a table the caller
            // may not see exists.
            throw new NotFoundException(UnknownTableException::forTable($table)->getMessage());
        }

        return $inspector->inspectTable($table);
    }

    private function readOnlyRedirect(TableInfo $info): ResponseInterface
    {
        $this->session->setFlash(self::FLASH_ERROR, sprintf(
            '"%s" has no primary key that Studio can safely round-trip; write operations are disabled.',
            $info->name
        ));

        return new RedirectResponse($this->gridUrl($info->name, []));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function gridUrl(string $table, array $params): string
    {
        return $this->router->route('studio.browse', ['table' => $table] + $this->pruned($params));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function stateUrl(string $route, string $table, array $params): string
    {
        return $this->router->route($route, ['table' => $table] + $this->pruned($params));
    }

    /**
     * Empty state must not clutter a URL: an empty filter or a missing sort
     * means "default", not a parameter.
     *
     * @param array<string, mixed> $params
     * @return array<string, mixed>
     */
    private function pruned(array $params): array
    {
        return array_filter(
            $params,
            static fn (mixed $value): bool => $value !== '' && $value !== null && $value !== []
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $template, array $data): ResponseInterface
    {
        $signedIn = $this->gate->isAuthenticated();

        $data['activePage'] = $data['activePage'] ?? match ($template) {
            'studio/tables' => 'tables',
            'studio/browse', 'studio/row-form', 'studio/row-detail' => 'data-browser',
            'studio/database-overview' => 'overview',
            default => '',
        };
        $data['databaseUnavailable'] = $data['databaseUnavailable'] ?? false;
        $data['csrfToken'] = $this->csrf->getToken();
        $data['csrfFieldName'] = $this->csrf->getFieldName();
        $data['flashSuccess'] = $this->session->getFlash(self::FLASH_SUCCESS, '');
        $data['flashError'] = $this->session->getFlash(self::FLASH_ERROR, '');
        $data['indexUrl'] = $this->router->route('studio.index');
        $data['tablesUrl'] = $this->router->route('studio.tables');
        $data['connectionsUrl'] = $this->router->route('studio.connections');
        $data['activeConnection'] = $this->connections->displayProfile() ?? [];
        $data['createTableUrl'] = $this->router->route('studio.schema.create_form');
        $data['databaseSetupUrl'] = $this->router->route('studio.database_admin.index');
        $data['databaseCreateFormUrl'] = $this->router->route('studio.database_admin.create_form');
        $data['commandsUrl'] = $this->router->route('studio.commands');
        $data['queriesUrl'] = $this->router->route('studio.queries');
        $data['signedIn'] = $signedIn;
        $data['logoutUrl'] = $signedIn ? $this->router->route('studio.logout') : '';

        return $this->view->render($template, $data)
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function assertCsrfToken(RequestInterface $request): void
    {
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }
    }
}
