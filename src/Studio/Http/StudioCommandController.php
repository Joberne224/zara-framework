<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Console\StudioCommandRunner;
use Zara\View\Interfaces\ViewInterface;

/** Authenticated web interface for a fixed allowlist of Zara Console commands. */
final class StudioCommandController
{
    public function __construct(
        private readonly StudioGate $gate,
        private readonly StudioCommandRunner $runner,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly ViewInterface $view,
    ) {
    }

    public function index(): ResponseInterface
    {
        $this->gate->assertPermission('database.query');

        return $this->render();
    }

    public function run(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('database.query');

        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }

        $name = trim($request->getPostParams()->getString('command'));
        $command = $this->runner->command($name);
        if ($command === null) {
            return $this->render('This command is not available in Studio.');
        }

        if ($command['requiresConfirmation']
            && $request->getPostParams()->getString('confirm') !== 'yes') {
            return $this->render('Confirm this operation before running the command.', $name);
        }

        try {
            $result = $this->runner->run($name, confirmed: true);
        } catch (\Throwable) {
            $result = [
                'name' => $name,
                'exitCode' => 1,
                'success' => false,
                'output' => 'The command could not be completed in this environment.',
                'truncated' => false,
            ];
        }

        return $this->render('', $name, $result);
    }

    /** @param array{name: string, exitCode: int, success: bool, output: string, truncated: bool}|null $result */
    private function render(string $formError = '', string $selectedCommand = '', ?array $result = null): ResponseInterface
    {
        return $this->view->render('studio/commands', [
            'activePage' => 'commands',
            'pageTitle' => 'Command center · Studio',
            'commands' => $this->runner->commands(),
            'selectedCommand' => $selectedCommand,
            'formError' => $formError,
            'commandResult' => $result ?? [],
            'flashError' => $this->session->getFlash('studio.command.error', ''),
            'flashSuccess' => $this->session->getFlash('studio.command.success', ''),
            'signedIn' => true,
            'indexUrl' => $this->router->route('studio.index'),
            'connectionsUrl' => $this->router->route('studio.connections'),
            'activeConnection' => [],
            'databaseSetupUrl' => $this->router->route('studio.database_admin.index'),
            'databaseCreateFormUrl' => $this->router->route('studio.database_admin.create_form'),
            'commandsUrl' => $this->router->route('studio.commands'),
            'queriesUrl' => $this->router->route('studio.queries'),
            'commandRunUrl' => $this->router->route('studio.commands.run'),
            'logoutUrl' => $this->router->route('studio.logout'),
            'csrfFieldName' => $this->csrf->getFieldName(),
            'csrfToken' => $this->csrf->getToken(),
        ])
            ->withHeader('Cache-Control', 'no-store, private')
            ->withHeader('Pragma', 'no-cache')
            ->withHeader('X-Frame-Options', 'DENY')
            ->withHeader('Content-Security-Policy', "frame-ancestors 'none'")
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }
}
