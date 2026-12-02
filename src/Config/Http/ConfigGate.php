<?php

declare(strict_types=1);

namespace Zara\Config\Http;

use Zara\Core\Config\Env;
use Zara\Core\Error\HttpException\NotFoundException;
use Zara\Core\Error\HttpException\UnauthorizedException;
use Zara\Core\Http\Interfaces\MiddlewareInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Http\StudioCredential;

/**
 * The Config gate: refuses the whole module outside a development environment
 * with a 404 — like StudioGate, a production mistake exposes no surface at
 * all — and requires the developer's STUDIO_* login inside dev, under its own
 * session key so Studio's own login is never touched.
 *
 * Fix applied: verified against the real StudioCredential of the v17 kernel —
 * isConfigured() and verify(string, string): bool are the exact methods
 * StudioController::doLogin itself uses.
 */
final class ConfigGate implements MiddlewareInterface
{
    public const SESSION_KEY = 'config.identity';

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

    public function assert(): void
    {
        $this->assertEnvironment();

        if (!$this->isAuthenticated()) {
            throw new UnauthorizedException('Config requires its own login.');
        }
    }

    public function assertEnvironment(): void
    {
        if (!Env::isDevelopment() || !$this->credential->isConfigured()) {
            throw new NotFoundException();
        }
    }

    public function isAuthenticated(): bool
    {
        return $this->session->has(self::SESSION_KEY);
    }

    public function signIn(string $username): void
    {
        $this->session->regenerate();
        $this->session->set(self::SESSION_KEY, $username);
    }

    public function signOut(): void
    {
        $this->session->remove(self::SESSION_KEY);
        $this->session->regenerate();
    }

    public function username(): string
    {
        return (string) $this->session->get(self::SESSION_KEY, '');
    }

    public function loginUrl(): string
    {
        return $this->router->route('config.login');
    }
}
