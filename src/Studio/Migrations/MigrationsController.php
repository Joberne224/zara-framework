<?php

declare(strict_types=1);

namespace Zara\Studio\Migrations;

use InvalidArgumentException;
use Throwable;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Database\Migrations\Exception\MigrationException;
use Zara\Database\Migrations\MigrationRunner;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Http\StudioGate;
use Zara\View\Interfaces\ViewInterface;

/**
 * The Migrations dashboard: one page that always shows exactly what the next
 * run or the next rollback would touch, and actions that require a typed
 * confirmation word. It delegates everything to MigrationRunner — the same
 * single entry point the migrate/migrate:rollback console commands use —
 * and never writes migration SQL or the configured migration history table itself.
 *
 * It is deliberately a Studio page rather than a parallel module: the gate,
 * the credential, the CSRF policy and the template engine are Studio's own
 * services, so the page cannot exist outside a development environment and
 * cannot grow a second login surface.
 */
final class MigrationsController
{
    private const FLASH_SUCCESS = 'studio.success';
    private const FLASH_ERROR = 'studio.error';

    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioConnectionManager $connections,
        private readonly MigrationRunner $runner,
        private readonly AppliedMigrations $status,
        private readonly MigrationSkeleton $generator,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function index(): ResponseInterface
    {
        $this->gate->assertPermission('database.view');

        $snapshot = $this->status->snapshot();

        return $this->render('studio/migrations', [
            'pageTitle' => 'Migrations · Studio',
            'appliedRows' => $snapshot['appliedRows'],
            'appliedCount' => count($snapshot['appliedRows']),
            'pending' => $snapshot['pending'],
            'pendingCount' => count($snapshot['pending']),
            'rollbackPreview' => $snapshot['lastBatch'],
            'activeConnection' => $this->connections->displayProfile() ?? [],
        ]);
    }

    public function run(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        $this->assertCsrfToken($request);

        try {
            if (trim($request->getPostParams()->getString('confirmation')) !== 'migrate') {
                throw new InvalidArgumentException('Type "migrate" to confirm applying pending migrations.');
            }
            $ran = $this->runner->migrate();
            $this->session->setFlash(
                self::FLASH_SUCCESS,
                $ran === []
                    ? 'Nothing to migrate: no pending migrations.'
                    : 'Applied: ' . implode(', ', $ran) . '.'
            );
        } catch (InvalidArgumentException | MigrationException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        } catch (Throwable) {
            $this->session->setFlash(self::FLASH_ERROR, 'The migration run failed. Check the database connection.');
        }

        return new RedirectResponse($this->router->route('studio.migrations'));
    }

    public function rollback(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        $this->assertCsrfToken($request);

        try {
            if (trim($request->getPostParams()->getString('confirmation')) !== 'rollback') {
                throw new InvalidArgumentException('Type "rollback" to confirm rolling back the last batch.');
            }
            $rolled = $this->runner->rollback();
            $this->session->setFlash(
                self::FLASH_SUCCESS,
                $rolled === []
                    ? 'Nothing to roll back: the last batch is empty.'
                    : 'Rolled back: ' . implode(', ', $rolled) . '.'
            );
        } catch (InvalidArgumentException | MigrationException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        } catch (Throwable) {
            $this->session->setFlash(self::FLASH_ERROR, 'The rollback failed. Check the database connection.');
        }

        return new RedirectResponse($this->router->route('studio.migrations'));
    }

    public function generate(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.structure');
        $this->assertCsrfToken($request);

        try {
            $fileName = $this->generator->create(trim($request->getPostParams()->getString('name')));
            $this->session->setFlash(self::FLASH_SUCCESS, sprintf('Migration file "%s" was created.', $fileName));
        } catch (InvalidArgumentException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }

        return new RedirectResponse($this->router->route('studio.migrations'));
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $template, array $data): ResponseInterface
    {
        return $this->view->render($template, $data + [
            'activePage' => 'migrations',
            'signedIn' => true,
            'migrationsUrl' => $this->router->route('studio.migrations'),
            'runUrl' => $this->router->route('studio.migrations.run'),
            'rollbackUrl' => $this->router->route('studio.migrations.rollback'),
            'generateUrl' => $this->router->route('studio.migrations.generate'),
            'indexUrl' => $this->router->route('studio.index'),
            'connectionsUrl' => $this->router->route('studio.connections'),
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form'),
            'commandsUrl' => $this->router->route('studio.commands'),
            'queriesUrl' => $this->router->route('studio.queries'),
            'logoutUrl' => $this->router->route('studio.logout'),
            'csrfFieldName' => $this->csrf->getFieldName(),
            'csrfToken' => $this->csrf->getToken(),
            'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''),
            'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
        ])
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
