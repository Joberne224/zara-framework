<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use RuntimeException;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\View\Interfaces\ViewInterface;

final class StudioAdminController
{
    private const FLASH_SUCCESS = 'studio.success';
    private const FLASH_ERROR = 'studio.error';

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioCredential $credentials,
        private readonly StudioConnectionManager $connections,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function index(): ResponseInterface
    {
        $this->gate->assertPermission('studio.accounts.manage');
        $permissions = [];
        foreach (StudioPermissionCatalog::ALL as $key => $description) $permissions[] = ['key' => $key, 'description' => $description];
        $accounts = $this->credentials->accounts();
        foreach ($accounts as &$account) {
            $account['permissionRows'] = [];
            foreach (StudioPermissionCatalog::ALL as $key => $description) {
                $account['permissionRows'][] = ['key' => $key, 'description' => $description, 'enabled' => in_array($key, $account['permissions'], true)];
            }
        }
        unset($account);
        return $this->render([
            'accounts' => $accounts,
            'permissions' => $permissions,
            'currentUsername' => $this->gate->identity(),
            'environmentManaged' => $this->credentials->isEnvironmentManaged($this->gate->identity()),
        ]);
    }

    public function create(RequestInterface $request): ResponseInterface
    {
        $this->authorizePost($request);
        try {
            $post = $request->getPostParams();
            $this->credentials->addAccount($post->getString('username'), $post->getString('password'), $this->stringList($post->getArray('permissions')));
            $this->session->setFlash(self::FLASH_SUCCESS, 'Studio administrator created.');
        } catch (RuntimeException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }
        return new RedirectResponse($this->router->route('studio.admins'));
    }

    public function update(RequestInterface $request): ResponseInterface
    {
        $this->authorizePost($request);
        $post = $request->getPostParams();
        try {
            $username = $post->getString('username');
            $password = $post->getString('password');
            $this->credentials->updateAccount($username, $this->stringList($post->getArray('permissions')), $password === '' ? null : $password);
            $this->session->setFlash(self::FLASH_SUCCESS, 'Administrator settings saved. Sign out and back in to apply permission changes to this session.');
        } catch (RuntimeException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }
        return new RedirectResponse($this->router->route('studio.admins'));
    }

    public function delete(RequestInterface $request): ResponseInterface
    {
        $this->authorizePost($request);
        $post = $request->getPostParams();
        $username = $post->getString('username');
        if ($post->getString('confirmation') !== 'DELETE ' . $username) {
            $this->session->setFlash(self::FLASH_ERROR, 'Type DELETE followed by the exact administrator username to confirm.');
            return new RedirectResponse($this->router->route('studio.admins'));
        }
        if (hash_equals($this->gate->identity(), $username)) {
            $this->session->setFlash(self::FLASH_ERROR, 'Sign in with another administrator before deleting this account.');
        } else {
            try {
                $this->credentials->deleteAccount($username);
                $this->session->setFlash(self::FLASH_SUCCESS, 'Studio administrator deleted.');
            } catch (RuntimeException $exception) {
                $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
            }
        }
        return new RedirectResponse($this->router->route('studio.admins'));
    }

    /** @param array<string, mixed> $data */
    private function render(array $data): ResponseInterface
    {
        return $this->view->render('studio/admins', $data + [
            'activePage' => 'admins', 'pageTitle' => 'Studio administrators', 'signedIn' => true,
            'indexUrl' => $this->router->route('studio.index'), 'tablesUrl' => $this->router->route('studio.tables'),
            'connectionsUrl' => $this->router->route('studio.connections'), 'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'commandsUrl' => $this->router->route('studio.commands'), 'queriesUrl' => $this->router->route('studio.queries'),
            'logoutUrl' => $this->router->route('studio.logout'), 'activeConnection' => $this->connections->displayProfile() ?? [],
            'csrfToken' => $this->csrf->getToken(), 'csrfFieldName' => $this->csrf->getFieldName(),
            'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''), 'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
        ])->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'")->withHeader('X-Content-Type-Options', 'nosniff');
    }

    private function authorizePost(RequestInterface $request): void
    {
        $this->gate->assertPermission('studio.accounts.manage');
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) throw new ForbiddenException('Invalid or missing CSRF token.');
    }

    /** @param array<mixed> $values @return list<string> */
    private function stringList(array $values): array
    {
        return array_values(array_filter($values, 'is_string'));
    }
}
