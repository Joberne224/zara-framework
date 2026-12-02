<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use InvalidArgumentException;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Exceptions\ConnectionException;
use Zara\Database\Exceptions\QueryException;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\View\Interfaces\ViewInterface;

final class StudioConnectionController
{
    private const FLASH_SUCCESS = 'studio.success';
    private const FLASH_ERROR = 'studio.connection.error';

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioConnectionManager $connections,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function form(): ResponseInterface
    {
        $this->gate->assertPermission('database.view');

        $profile = $this->connections->displayProfile() ?? [
            'driver' => 'mysql',
            'host' => '',
            'port' => '',
            'database' => '',
            'username' => '',
            'ssl_ca' => '',
        ];

        return $this->view->render('studio/connection', [
            'activePage' => 'connection',
            'pageTitle' => 'Database connection · Studio',
            'profile' => $profile,
            'connected' => $this->connections->hasProfile(),
            'activeConnection' => $this->connections->hasProfile() ? $profile : [],
            'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''),
            'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
            'csrfToken' => $this->csrf->getToken(),
            'csrfFieldName' => $this->csrf->getFieldName(),
            'connectUrl' => $this->router->route('studio.connection.connect'),
            'disconnectUrl' => $this->router->route('studio.connection.disconnect'),
            'indexUrl' => $this->router->route('studio.index'),
            'tablesUrl' => $this->router->route('studio.tables'),
            'connectionsUrl' => $this->router->route('studio.connections'),
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form'),
            'commandsUrl' => $this->router->route('studio.commands'),
            'queriesUrl' => $this->router->route('studio.queries'),
            'logoutUrl' => $this->router->route('studio.logout'),
            'signedIn' => true,
        ])
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    public function connect(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.view');
        $this->assertCsrfToken($request);

        $post = $request->getPostParams();
        $profile = [
            'driver' => strtolower(trim($post->getString('driver'))),
            'host' => trim($post->getString('host')),
            'port' => trim($post->getString('port')),
            'database' => trim($post->getString('database')),
            'username' => trim($post->getString('username')),
            'password' => $post->getString('password'),
            'ssl_ca' => trim($post->getString('ssl_ca')),
        ];
        if ($profile['port'] === '') {
            $profile['port'] = $profile['driver'] === 'postgres' ? '5432' : '3306';
        }
        if ($profile['driver'] === 'sqlite') {
            $profile['host'] = '';
            $profile['port'] = '';
            $profile['username'] = '';
            $profile['password'] = '';
            $profile['ssl_ca'] = '';
        }

        if ($profile['password'] === '' && $this->connections->reusesPassword($profile)) {
            $current = $this->connections->profile();
            $profile['password'] = $current['password'] ?? '';
        }

        try {
            $this->connections->connect($profile);
        } catch (InvalidArgumentException | ConnectionException | QueryException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());

            return new RedirectResponse($this->router->route('studio.connections'));
        }

        $this->session->setFlash(self::FLASH_SUCCESS, 'Database connection verified and selected for this Studio session.');

        return new RedirectResponse($this->router->route('studio.index'));
    }

    public function disconnect(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.view');
        $this->assertCsrfToken($request);

        $this->connections->disconnect();
        $this->session->setFlash(self::FLASH_SUCCESS, 'Studio database connection cleared.');

        return new RedirectResponse($this->router->route('studio.connections'));
    }

    public function test(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.view');
        $this->assertCsrfToken($request);
        try {
            $this->connections->verifyActive();
            $this->session->setFlash(self::FLASH_SUCCESS, 'Connection test successful.');
        } catch (\Throwable $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }
        return new RedirectResponse($this->router->route('studio.index'));
    }

    private function assertCsrfToken(RequestInterface $request): void
    {
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }
    }
}
