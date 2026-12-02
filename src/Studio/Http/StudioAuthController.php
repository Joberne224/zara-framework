<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\View\Interfaces\ViewInterface;

final class StudioAuthController
{
    use StudioControllerSupport;

    private const LOGIN_FAILURES = 'studio.login.failures';
    private const LOGIN_LOCKED_UNTIL = 'studio.login.locked_until';
    private const LOGIN_FAILURE_LIMIT = 5;
    private const LOGIN_LOCK_SECONDS = 300;

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioCredential $credential,
        private readonly StudioConnectionManager $connections,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function loginForm(): ResponseInterface
    {
        $this->gate->assertEnvironment();

        if ($this->gate->isAuthenticated()) {
            return new RedirectResponse($this->landingUrl());
        }

        $configured = $this->credential->isConfigured();
        return $this->render('studio/login', [
            'pageTitle' => $configured ? 'Sign in · Studio' : 'Create Studio account',
            'configured' => $configured,
            'action' => $this->router->route($configured ? 'studio.login.submit' : 'studio.signup.submit'),
        ]);
    }

    public function doSignup(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertEnvironment();
        $this->assertCsrfToken($request);
        if ($this->credential->isConfigured()) {
            return new RedirectResponse($this->router->route('studio.login'));
        }

        $post = $request->getPostParams();
        $username = trim($post->getString('username'));
        $password = $post->getString('password');
        $confirmation = $post->getString('password_confirmation');
        if ($username === '' || strlen($password) < 12 || strlen($password) > 72 || !hash_equals($password, $confirmation)) {
            $this->session->setFlash(
                self::FLASH_ERROR,
                'Use a username, a password between 12 and 72 bytes, and matching confirmation.'
            );
            return new RedirectResponse($this->router->route('studio.login'));
        }

        if (!$this->credential->createInitialAccount($username, $password)) {
            $this->session->setFlash(
                self::FLASH_ERROR,
                'Studio setup could not be saved. Check that the project storage directory is writable; refresh if credentials were just created.'
            );
            return new RedirectResponse($this->router->route('studio.login'));
        }

        $this->session->setFlash(self::FLASH_SUCCESS, 'Studio account created. Sign in with your new credentials.');
        return new RedirectResponse($this->router->route('studio.login'));
    }

    public function doLogin(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertEnvironment();
        $this->assertCsrfToken($request);

        $post = $request->getPostParams();
        $lockedUntil = $this->session->get(self::LOGIN_LOCKED_UNTIL, 0);
        if (is_int($lockedUntil) && $lockedUntil > time()) {
            $remaining = max(1, $lockedUntil - time());
            $this->session->setFlash(
                self::FLASH_ERROR,
                sprintf('Too many sign-in attempts. Try again in %d seconds.', $remaining)
            );

            return new RedirectResponse($this->router->route('studio.login'));
        }
        if (is_int($lockedUntil) && $lockedUntil > 0) {
            $this->session->remove(self::LOGIN_LOCKED_UNTIL);
            $this->session->remove(self::LOGIN_FAILURES);
        }

        if (!$this->credential->verify($post->getString('username'), $post->getString('password'))) {
            // One message for a wrong username and a wrong password alike.
            $failures = max(0, (int) $this->session->get(self::LOGIN_FAILURES, 0)) + 1;
            if ($failures >= self::LOGIN_FAILURE_LIMIT) {
                $this->session->set(self::LOGIN_LOCKED_UNTIL, time() + self::LOGIN_LOCK_SECONDS);
                $this->session->setFlash(self::FLASH_ERROR, 'Too many sign-in attempts. Try again in 5 minutes.');
            } else {
                $this->session->set(self::LOGIN_FAILURES, $failures);
                $this->session->setFlash(self::FLASH_ERROR, 'Invalid Studio credentials.');
            }

            return new RedirectResponse($this->router->route('studio.login'));
        }

        $this->session->remove(self::LOGIN_FAILURES);
        $this->session->remove(self::LOGIN_LOCKED_UNTIL);
        $this->gate->signIn($post->getString('username'));
        $this->csrf->refresh();

        return new RedirectResponse($this->landingUrl());
    }

    public function logout(RequestInterface $request): ResponseInterface
    {
        $this->gate->assert();
        $this->assertCsrfToken($request);

        $this->connections->disconnect();
        $this->gate->signOut();
        $this->csrf->refresh();
        $this->session->setFlash(self::FLASH_SUCCESS, 'Signed out of Studio.');

        return new RedirectResponse($this->router->route('studio.login'));
    }

    private function landingUrl(): string
    {
        $permissions = $this->gate->permissions();
        foreach ([
            'database.view' => 'studio.index',
            'database.data.read' => 'studio.data',
            'database.create' => 'studio.database_admin.create_form',
            'database.delete' => 'studio.database_admin.index',
            'database.structure' => 'studio.schema.create_form',
            'database.query' => 'studio.queries',
            'database.users' => 'studio.users',
            'studio.accounts.manage' => 'studio.admins',
        ] as $permission => $route) {
            if (in_array($permission, $permissions, true)) return $this->router->route($route);
        }
        return $this->router->route('studio.index');
    }
}
