<?php
declare(strict_types=1);

namespace Zara\Auth;

use Zara\Auth\Interfaces\AuthenticationInterface;
use Zara\Auth\Interfaces\IdentityInterface;
use Zara\Auth\Interfaces\IdentityProviderInterface;
use Zara\Auth\Interfaces\RefreshableIdentityProviderInterface;
use Zara\Auth\Interfaces\IdentityStorageInterface;

final class Authentication implements AuthenticationInterface
{
    private ?IdentityInterface $validatedStoredIdentity = null;
    private ?IdentityInterface $validatedIdentity = null;

    public function __construct(
        private readonly IdentityProviderInterface $provider,
        private readonly IdentityStorageInterface $storage,
    ) {
    }

    public function authenticate(string $identifier, string $password): bool
    {
        $this->clearValidatedIdentity();
        $identity = $this->provider->retrieveByCredentials($identifier, $password);

        if ($identity === null) {
            return false;
        }

        $this->storage->set($identity);

        return true;
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function user(): ?IdentityInterface
    {
        $identity = $this->storage->get();
        if ($identity === null) {
            $this->clearValidatedIdentity();

            return null;
        }

        if (!$this->provider instanceof RefreshableIdentityProviderInterface) {
            $this->clearValidatedIdentity();

            return $identity;
        }

        if ($this->validatedStoredIdentity !== null
            && $this->validatedStoredIdentity->getId() === $identity->getId()
            && $this->validatedStoredIdentity->getRoles() === $identity->getRoles()) {
            return $this->validatedIdentity;
        }

        $this->clearValidatedIdentity();
        $freshIdentity = $this->provider->refreshIdentity($identity);
        if ($freshIdentity === null) {
            $this->storage->clear();
            $this->clearValidatedIdentity();

            return null;
        }

        // The container is built per HTTP request. Reuse this validated result
        // when middleware and the controller both ask for the current user.
        $this->validatedStoredIdentity = $identity;
        $this->validatedIdentity = $freshIdentity;

        return $freshIdentity;
    }

    public function logout(): void
    {
        $this->storage->clear();
        $this->clearValidatedIdentity();
    }

    private function clearValidatedIdentity(): void
    {
        $this->validatedStoredIdentity = null;
        $this->validatedIdentity = null;
    }
}
