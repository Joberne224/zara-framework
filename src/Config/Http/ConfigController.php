<?php

declare(strict_types=1);

namespace Zara\Config\Http;

use InvalidArgumentException;
use Zara\Config\Editor\EnvFile;
use Zara\Config\Editor\EnvSchema;
use Zara\Config\Editor\EnvValidator;
use Zara\Config\Exceptions\EnvWriteException;
use Zara\Core\Error\HttpException\ForbiddenException;
use Zara\Core\Http\Interfaces\CsrfTokenManagerInterface;
use Zara\Core\Http\Interfaces\RequestInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\Interfaces\SessionInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Routing\Interfaces\RouterInterface;
use Zara\Studio\Database\StudioConnectionManager;
use Zara\Studio\Http\StudioGate;
use Zara\View\Interfaces\ViewInterface;

/**
 * HTTP adapter for the environment editor inside Studio. Every action checks
 * the dedicated permission and every mutation validates CSRF. Secret values
 * are never rendered or logged — only key names are.
 */
final class ConfigController
{
    private const FLASH_SUCCESS = 'config.success';
    private const FLASH_ERROR = 'config.error';

    public function __construct(
        private readonly StudioGate $gate,
        private readonly EnvFile $file,
        private readonly EnvSchema $schema,
        private readonly EnvValidator $validator,
        private readonly CsrfTokenManagerInterface $csrf,
        private readonly SessionInterface $session,
        private readonly RouterInterface $router,
        private readonly StudioConnectionManager $connections,
        private readonly ViewInterface $view,
    ) {
    }

    public function index(): ResponseInterface
    {
        $this->gate->assertPermission('environment.manage');

        // Check file status and initialize if missing
        $fileStatus = $this->file->validateFile();
        $fileInitialized = false;

        if ($fileStatus === 'missing') {
            $this->file->initialize();
            $fileInitialized = true;
            $fileStatus = 'valid';
        }

        $entries = $this->file->entries();
        $groups = [];
        foreach ($entries as $entry) {
            $group = $this->schema->groupOf($entry['key']);
            $editable = $this->schema->isCreatable($entry['key']);
            $secret = $this->schema->isSecret($entry['key'])
                || preg_match('/(?:PASS|PASSWORD|HASH|SECRET|KEY|TOKEN|DSN)$/i', $entry['key']) === 1;
            $isCommented = $entry['commented'] ?? false;
            $isActive = !$isCommented;

            $groups[$group][] = [
                'key' => $entry['key'],
                'masked' => $secret,
                'value' => $secret ? '' : $entry['value'],
                'commented' => $isCommented,
                'active' => $isActive,
                'editable' => $editable,
                'typeLabel' => $isCommented ? 'commented' : $this->schema->typeLabel($entry['key']),
                'typeTag' => $isCommented
                    ? 'commented'
                    : ($editable ? ($secret ? 'secret' : $this->schema->typeLabel($entry['key'])) : 'read-only'),
                'badgeClass' => $secret ? 'badge-secret' : ($editable ? '' : 'badge-readonly'),
                'url' => $this->router->route('studio.environment.update'),
                'deleteAction' => $this->router->route('studio.environment.delete'),
                'toggleAction' => $this->router->route('studio.environment.toggle'),
            ];
        }

        // Flat sections with pre-computed counts: the template engine stays a
        // plain regex engine, so the view never needs key/value iteration or
        // length filters.
        $sections = [];
        foreach ($this->schema->groups() as $group) {
            if (!isset($groups[$group])) {
                continue;
            }
            $sections[] = ['name' => $group, 'rows' => $groups[$group], 'count' => count($groups[$group])];
        }

        $backups = $this->file->backups();

        return $this->render('studio/environment', [
            'pageTitle' => 'Environment · Studio',
            'signedInAs' => $this->gate->identity(),
            'sections' => $sections,
            'sectionCount' => count($sections),
            'fileErrors' => $this->validator->validateFile($entries),
            'fileStatus' => $fileStatus,
            'fileInitialized' => $fileInitialized,
            'backups' => $backups,
            'latestBackup' => $backups[0] ?? '',
            'backupCount' => count($backups),
            'createUrl' => $this->router->route('studio.environment.create'),
            'restoreUrl' => $this->router->route('studio.environment.restore'),
            'deleteAction' => $this->router->route('studio.environment.delete'),
            'toggleAction' => $this->router->route('studio.environment.toggle'),
        ]);
    }

    public function update(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('environment.manage');
        $this->assertCsrf($request);

        $post = $request->getPostParams();
        $key = trim($post->getString('key'));
        $value = trim($post->getString('value'));
        try {
            if ($key === '' || !$this->schema->isCreatable($key)) {
                throw new InvalidArgumentException('This key is read-only in Config.');
            }
            $error = $this->schema->validate($key, $value);
            if ($error !== null) {
                throw new InvalidArgumentException($error);
            }
            $this->file->write($key, $value);
            $this->session->setFlash(self::FLASH_SUCCESS, sprintf('Key "%s" was saved.', $key));
        } catch (InvalidArgumentException | EnvWriteException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }

        return new RedirectResponse($this->router->route('studio.environment'));
    }

    public function create(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('environment.manage');
        $this->assertCsrf($request);

        $post = $request->getPostParams();
        $key = trim($post->getString('key'));
        $value = trim($post->getString('value'));
        try {
            $error = $this->schema->validate($key, $value);
            if ($error !== null) {
                throw new InvalidArgumentException($error);
            }
            if ($this->file->exists($key)) {
                throw new InvalidArgumentException(sprintf('Key "%s" already exists.', $key));
            }
            $this->file->write($key, $value);
            $this->session->setFlash(self::FLASH_SUCCESS, sprintf('Key "%s" was created.', $key));
        } catch (InvalidArgumentException | EnvWriteException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }

        return new RedirectResponse($this->router->route('studio.environment'));
    }

    public function restore(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('environment.manage');
        $this->assertCsrf($request);

        $confirmation = trim($request->getPostParams()->getString('confirmation'));
        try {
            if ($confirmation !== 'restore') {
                throw new InvalidArgumentException('The confirmation must exactly match "restore".');
            }
            $this->file->restoreLatestBackup();
            $this->session->setFlash(self::FLASH_SUCCESS, 'The .env file was restored from the latest backup.');
        } catch (InvalidArgumentException | EnvWriteException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }

        return new RedirectResponse($this->router->route('studio.environment'));
    }

    public function delete(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('environment.manage');
        $this->assertCsrf($request);

        $post = $request->getPostParams();
        $key = trim($post->getString('key'));
        try {
            if ($key === '' || !$this->schema->isCreatable($key)) {
                throw new InvalidArgumentException('This key is read-only in Config.');
            }
            if (!$this->file->exists($key)) {
                throw new InvalidArgumentException(sprintf('Key "%s" does not exist.', $key));
            }
            $this->file->remove($key);
            $this->session->setFlash(self::FLASH_SUCCESS, sprintf('Key "%s" was deleted.', $key));
        } catch (InvalidArgumentException | EnvWriteException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }

        return new RedirectResponse($this->router->route('studio.environment'));
    }

    public function toggle(RequestInterface $request): ResponseInterface
    {
        $this->gate->assertPermission('environment.manage');
        $this->assertCsrf($request);

        $post = $request->getPostParams();
        $key = trim($post->getString('key'));
        try {
            if ($key === '' || !$this->schema->isCreatable($key)) {
                throw new InvalidArgumentException('This key is read-only in Config.');
            }
            if (!$this->file->exists($key)) {
                throw new InvalidArgumentException(sprintf('Key "%s" does not exist.', $key));
            }
            $entry = $this->file->getEntry($key);
            $this->file->toggleComment($key);
            $newState = $entry['commented'] ? 'enabled' : 'disabled';
            $this->session->setFlash(self::FLASH_SUCCESS, sprintf('Variable "%s" was %s.', $key, $newState));
        } catch (InvalidArgumentException | EnvWriteException $exception) {
            $this->session->setFlash(self::FLASH_ERROR, $exception->getMessage());
        }

        return new RedirectResponse($this->router->route('studio.environment'));
    }

    public function legacyRedirect(): ResponseInterface
    {
        return new RedirectResponse($this->router->route('studio.environment'));
    }

    private function assertCsrf(RequestInterface $request): void
    {
        $token = $request->getPostParams()->get($this->csrf->getFieldName());
        if (!$this->csrf->isValid($token)) {
            throw new ForbiddenException('Invalid or missing CSRF token.');
        }
    }

    /**
     * @param array<string, mixed> $data
     */
    private function render(string $template, array $data): ResponseInterface
    {
        return $this->view->render($template, $data + [
            'signedIn' => true,
            'activePage' => 'environment',
            'indexUrl' => $this->router->route('studio.index'),
            'logoutUrl' => $this->router->route('studio.logout'),
            'activeConnection' => $this->connections->displayProfile() ?? [],
            'flashSuccess' => $this->session->getFlash(self::FLASH_SUCCESS, ''),
            'flashError' => $this->session->getFlash(self::FLASH_ERROR, ''),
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
