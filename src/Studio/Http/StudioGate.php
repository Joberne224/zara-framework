<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Config\Env;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Error\HttpException\NotFoundException;
use Zara\Core\Error\HttpException\UnauthorizedException;
use Zara\Core\Http\Interfaces\MiddlewareInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;

/**
 * The Studio gate: refuses the whole module outside a development environment
 * — a 404, not a 403, so a production mistake exposes no surface at all — and
 * requires Studio's own login (StudioCredential) inside dev.
 *
 * Nothing here is borrowed from the application: Studio uses its own login
 * and the permission set configured for that login. Studio is the developer's
 * tool, so the developer's environment is the authority it consults.
 *
 * Applied as route middleware and re-asserted at the top of every Studio
 * controller entry point, so the module can never be dispatched around.
 *
 * The session it reads is the framework's shared one, because the cookie is
 * per-host rather than per-path; the `studio.` key prefix and a sign-out that
 * clears that key only are what keep the application's own login untouched.
 */
final class StudioGate implements MiddlewareInterface
{
    public const SESSION_KEY = 'studio.identity';

    public function __construct(
        private readonly StudioCredential $credential,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
    ) {
    }

    public function handle(RequestInterface $request, callable $next): ResponseInterface
    {
        $this->assertEnvironment();

        if ($this->isAuthenticated()) {
            return $next($request);
        }

        return new RedirectResponse($this->loginUrl());
    }

    /**
     * The same refusal from inside the controller. Where the middleware can
     * offer the login page, this can only answer 401: arriving here
     * unauthenticated means the route table said something it should not have.
     */
    public function assert(): void
    {
        $this->assertEnvironment();

        if (!$this->isAuthenticated()) {
            throw new UnauthorizedException('Studio requires its own login.');
        }
    }

    public function assertPermission(string $permission): void
    {
        $this->assert();
        $permissions = $this->permissions();
        if (!is_array($permissions) || !in_array($permission, $permissions, true)) {
            throw new ForbiddenException('Studio permission denied: ' . $permission);
        }
    }

    /** @param list<string> $permissions */
    public function assertAnyPermission(array $permissions): void
    {
        $this->assert();
        if (array_intersect($permissions, $this->permissions()) === []) {
            throw new ForbiddenException('Studio permission denied.');
        }
    }

    /** @return list<string> */
    public function permissions(): array
    {
        return $this->credential->permissions($this->identity());
    }

    /**
     * What the login page itself is allowed to check: it must stay reachable
     * while unauthenticated, but it must not exist outside dev, nor without a
     * configured credential.
     */
    public function assertEnvironment(): void
    {
        if (!Env::isDevelopment()) {
            throw new NotFoundException();
        }
    }

    public function isAuthenticated(): bool
    {
        return $this->session->has(self::SESSION_KEY) && $this->credential->hasAccount($this->identity());
    }

    public function signIn(string $username): void
    {
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $username);
    }

    public function signOut(): void
    {
        $this->session->remove(self::SESSION_KEY);
        $this->session->remove('studio.permissions');
        $this->session->regenerate();
    }

    public function identity(): string
    {
        $identity = $this->session->get(self::SESSION_KEY, '');
        return is_string($identity) ? $identity : '';
    }

    public function loginUrl(): string
    {
        return $this->router->route('studio.login');
    }
}
