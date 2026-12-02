<?php

declare(strict_types=1);

namespace Zara\Studio\Http;

use RuntimeException;
use UnexpectedValueException;
use Zara\Auth\Hash\NativePasswordHasher;
use Zara\Core\Config\Env;

/** Studio-only administrator accounts, separate from application and SGBD users. */
final class StudioCredential
{
    public const USER_VAR = 'STUDIO_USER';
    public const HASH_VAR = 'STUDIO_PASSWORD_HASH';

    private readonly NativePasswordHasher $hasher;
    private readonly string $credentialsPath;
    /** @var array<string, array{password_hash:string, permissions:list<string>}> */
    private array $accounts = [];
    private ?string $environmentUsername = null;

    public function __construct(string $projectRoot)
    {
        $this->hasher = new NativePasswordHasher();
        $this->credentialsPath = StudioResources::credentialsPath($projectRoot);
        $environmentUsername = Env::raw(self::USER_VAR);
        $environmentHash = Env::raw(self::HASH_VAR);
        $storedAccounts = $this->readStoredAccounts();
        if ($environmentUsername !== null && $environmentHash !== null) {
            $this->environmentUsername = $environmentUsername;
            $this->accounts = [$environmentUsername => [
                'password_hash' => $environmentHash,
                'permissions' => StudioPermissionCatalog::configured(),
            ]] + $storedAccounts;
        } else {
            $this->accounts = $storedAccounts;
        }
    }

    public function isConfigured(): bool { return $this->accounts !== []; }
    public function canManageAccounts(): bool { return true; }
    public function isEnvironmentManaged(string $username): bool { return $this->environmentUsername === $username; }
    public function hasAccount(string $username): bool { return isset($this->accounts[$username]); }

    public function verify(string $username, string $password): bool
    {
        $hash = $this->accounts[$username]['password_hash'] ?? null;
        return $username !== '' && $password !== '' && is_string($hash) && $this->hasher->verify($password, $hash);
    }

    /** @return list<string> */
    public function permissions(?string $username = null): array
    {
        $username ??= '';
        return $this->accounts[$username]['permissions'] ?? [];
    }

    /** @return list<array{username:string, permissions:list<string>}> */
    public function accounts(): array
    {
        $result = [];
        foreach ($this->accounts as $username => $account) {
            $result[] = ['username' => (string) $username, 'permissions' => $account['permissions'], 'environmentManaged' => $this->isEnvironmentManaged((string) $username)];
        }
        return $result;
    }

    public function createInitialAccount(string $username, string $password): bool
    {
        $username = trim($username);
        if ($this->isConfigured() || !$this->validUsername($username) || !$this->validPassword($password)) return false;
        $permissions = StudioPermissionCatalog::configured();
        if (!$this->hasActivePermission($permissions)) return false;
        $this->accounts[$username] = ['password_hash' => $this->hasher->hash($password), 'permissions' => $permissions];
        try {
            $this->saveAccounts(true);
            return true;
        } catch (RuntimeException) {
            $this->accounts = [];
            return false;
        }
    }

    /** @param list<string> $permissions */
    public function addAccount(string $username, string $password, array $permissions): void
    {
        $username = trim($username);
        if (!$this->canManageAccounts()) throw new RuntimeException('Studio administrator accounts are controlled by environment credentials.');
        if (!$this->validUsername($username) || isset($this->accounts[$username])) throw new RuntimeException('Choose an unused username using 1–64 letters, digits, dots, dashes or underscores.');
        if (!$this->validPassword($password)) throw new RuntimeException('Use a password between 12 and 72 bytes.');
        $normalizedPermissions = $this->normalizePermissions($permissions);
        if (!$this->hasActivePermission($normalizedPermissions)) throw new RuntimeException('Select at least one permission supported by the current Studio features.');
        $this->accounts[$username] = ['password_hash' => $this->hasher->hash($password), 'permissions' => $normalizedPermissions];
        $this->assertManagerRemains();
        $this->saveAccounts();
    }

    /** @param list<string> $permissions */
    public function updateAccount(string $username, array $permissions, ?string $newPassword = null): void
    {
        if (!$this->canManageAccounts() || !isset($this->accounts[$username])) throw new RuntimeException('The Studio administrator account was not found or is environment-managed.');
        if ($this->isEnvironmentManaged($username)) throw new RuntimeException('Change this administrator through STUDIO_USER and STUDIO_PASSWORD_HASH.');
        if ($newPassword !== null && $newPassword !== '' && !$this->validPassword($newPassword)) throw new RuntimeException('Use a password between 12 and 72 bytes.');
        $normalizedPermissions = $this->normalizePermissions($permissions);
        if (!$this->hasActivePermission($normalizedPermissions)) throw new RuntimeException('Select at least one permission supported by the current Studio features.');
        $this->accounts[$username]['permissions'] = $normalizedPermissions;
        if ($newPassword !== null && $newPassword !== '') $this->accounts[$username]['password_hash'] = $this->hasher->hash($newPassword);
        $this->assertManagerRemains();
        $this->saveAccounts();
    }

    public function deleteAccount(string $username): void
    {
        if (!$this->canManageAccounts() || !isset($this->accounts[$username])) throw new RuntimeException('The Studio administrator account was not found or is environment-managed.');
        if ($this->isEnvironmentManaged($username)) throw new RuntimeException('Change this administrator through STUDIO_USER and STUDIO_PASSWORD_HASH.');
        if (count($this->accounts) <= 1) throw new RuntimeException('Keep at least one Studio administrator account.');
        unset($this->accounts[$username]);
        $this->assertManagerRemains();
        $this->saveAccounts();
    }

    public function configuredUser(): ?string
    {
        $username = array_key_first($this->accounts);
        return $username === null ? null : (string) $username;
    }

    public function hashDescription(): string
    {
        $hash = $this->accounts[array_key_first($this->accounts) ?? '']['password_hash'] ?? '';
        if ($hash === '') return 'absent';
        $info = password_get_info($hash);
        $cost = $info['options']['cost'] ?? null;
        return sprintf('%d octets, algo=%s%s', strlen($hash), $info['algoName'], $cost === null ? '' : sprintf(', cost=%d', $cost));
    }

    /** @return array<string, array{password_hash:string, permissions:list<string>}> */
    private function readStoredAccounts(): array
    {
        $storagePath = dirname($this->credentialsPath);
        if (is_link($storagePath) || is_link($this->credentialsPath)) throw new RuntimeException('Studio credentials must not be stored through a symbolic link.');
        if (!file_exists($this->credentialsPath)) return [];
        if (!is_file($this->credentialsPath) || !is_readable($this->credentialsPath)) throw new RuntimeException('The Studio credentials file is not a readable regular file.');
        $stored = require $this->credentialsPath;
        if (!is_array($stored)) throw new UnexpectedValueException('The Studio credentials file has an invalid format.');
        if (isset($stored['username'], $stored['password_hash'])) {
            $stored = ['accounts' => [$stored['username'] => ['password_hash' => $stored['password_hash'], 'permissions' => StudioPermissionCatalog::configured()]]];
        }
        if (!is_array($stored['accounts'] ?? null)) throw new UnexpectedValueException('The Studio credentials file has an invalid account list.');
        $accounts = [];
        foreach ($stored['accounts'] as $username => $account) {
            if (!is_string($username) && !is_int($username)) throw new UnexpectedValueException('The Studio credentials file contains an invalid username.');
            $username = (string) $username;
            if (!$this->validStoredUsername($username) || !is_array($account)
                || !is_string($account['password_hash'] ?? null) || $account['password_hash'] === '') {
                throw new UnexpectedValueException('The Studio credentials file contains an invalid account.');
            }
            $permissions = $account['permissions'] ?? StudioPermissionCatalog::configured();
            if (!is_array($permissions)) throw new UnexpectedValueException('The Studio credentials file contains an invalid permission list.');
            $accounts[$username] = ['password_hash' => $account['password_hash'], 'permissions' => $this->normalizePermissions($permissions)];
        }
        return $accounts;
    }

    private function saveAccounts(bool $mustNotExist = false): void
    {
        $storagePath = dirname($this->credentialsPath);
        if (is_link($storagePath) || is_link($this->credentialsPath)) throw new RuntimeException('Studio credentials must not be stored through a symbolic link.');
        if (!is_dir($storagePath) && !mkdir($storagePath, 0700, true) && !is_dir($storagePath)) throw new RuntimeException('Unable to create Studio storage.');
        if ($mustNotExist && file_exists($this->credentialsPath)) throw new RuntimeException('Studio credentials already exist.');
        $temporaryPath = tempnam($storagePath, '.studio-credentials-');
        if ($temporaryPath === false) throw new RuntimeException('Unable to prepare the Studio credential update.');
        try {
            $persistentAccounts = $this->accounts;
            if ($this->environmentUsername !== null) unset($persistentAccounts[$this->environmentUsername]);
            $contents = "<?php\ndeclare(strict_types=1);\n\nreturn " . var_export(['accounts' => $persistentAccounts], true) . ";\n";
            if (chmod($temporaryPath, 0600) === false || file_put_contents($temporaryPath, $contents, LOCK_EX) !== strlen($contents)) throw new RuntimeException('Unable to write the Studio credential update.');
            if ($mustNotExist) {
                if (@link($temporaryPath, $this->credentialsPath) === false) throw new RuntimeException('Studio credentials already exist or cannot be created.');
            } elseif (!rename($temporaryPath, $this->credentialsPath)) {
                throw new RuntimeException('Unable to save Studio administrator accounts.');
            }
        } finally {
            if (is_file($temporaryPath)) @unlink($temporaryPath);
        }
    }

    private function validUsername(string $username): bool
    {
        return strlen($username) >= 1 && strlen($username) <= 64 && preg_match('/^[A-Za-z0-9_.-]+$/D', $username) === 1;
    }

    private function validStoredUsername(string $username): bool
    {
        return $username !== '' && strlen($username) <= 255 && preg_match('/[\x00-\x1F\x7F]/', $username) !== 1;
    }

    private function validPassword(string $password): bool { return strlen($password) >= 12 && strlen($password) <= 72; }

    /** @param array<mixed> $permissions @return list<string> */
    private function normalizePermissions(array $permissions): array
    {
        return array_values(array_intersect(array_keys(StudioPermissionCatalog::ALL), array_filter($permissions, 'is_string')));
    }

    private function assertManagerRemains(): void
    {
        foreach ($this->accounts as $account) {
            if (in_array('studio.accounts.manage', $account['permissions'], true)) return;
        }
        throw new RuntimeException('At least one administrator must keep studio.accounts.manage.');
    }

    /** @param list<string> $permissions */
    private function hasActivePermission(array $permissions): bool
    {
        return array_diff($permissions, ['database.backup', 'database.restore']) !== [];
    }
}
