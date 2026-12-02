<?php

declare(strict_types=1);

namespace Zara\Core\Media;

use Zara\Auth\Interfaces\AuthenticationInterface;
use Zara\Authorization\Interfaces\AuthorizationInterface;
use Zara\Core\Http\Interfaces\ResponseInterface;
use Zara\Core\Http\RedirectResponse;
use Zara\Core\Http\Response;
use Zara\Core\Storage\DiskInterface;
use Zara\Core\Storage\Exceptions\StorageException;

final class MediaAccessController
{
    public function __construct(
        private readonly AuthenticationInterface $authentication,
        private readonly AuthorizationInterface $authorization,
        private readonly MediaRepository $media,
        private readonly DiskInterface $disk,
    ) {
    }

    public function show(string $id): ResponseInterface
    {
        $authorized = $this->authorizedAsset($id);
        if ($authorized instanceof ResponseInterface) {
            return $authorized;
        }

        try {
            $contents = $this->disk->read($authorized->path);
        } catch (StorageException) {
            return new Response('Not found', 404);
        }

        $disposition = str_starts_with($authorized->mimeType, 'image/')
            && $authorized->mimeType !== 'image/svg+xml'
            ? 'inline'
            : 'attachment';

        return new Response($contents, 200, [
            'Content-Type' => $authorized->mimeType,
            'Content-Disposition' => $disposition,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    public function thumbnail(string $id): ResponseInterface
    {
        $authorized = $this->authorizedAsset($id);
        if ($authorized instanceof ResponseInterface) {
            return $authorized;
        }

        if ($authorized->thumbnailPath === null || !$this->disk->exists($authorized->thumbnailPath)) {
            return new Response('Not found', 404);
        }

        try {
            $contents = $this->disk->read($authorized->thumbnailPath);
        } catch (StorageException) {
            return new Response('Not found', 404);
        }

        return new Response($contents, 200, [
            'Content-Type' => 'image/jpeg',
            'Content-Disposition' => 'inline',
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]);
    }

    private function authorizedAsset(string $id): MediaAsset|ResponseInterface
    {
        $identity = $this->authentication->user();
        if ($identity === null) {
            return new RedirectResponse('/login');
        }

        if ($id === '' || !ctype_digit($id) || (int) $id < 1) {
            return new Response('Not found', 404);
        }

        $asset = $this->media->findOwned((int) $id, $identity->getId());
        if ($asset === null && $this->authorization->isGranted($identity, 'media.read.any')) {
            $candidate = $this->media->find((int) $id);
            $asset = $candidate instanceof MediaAsset ? $candidate : null;
        }

        if ($asset === null || !$this->authorization->isGranted($identity, 'media.read', $asset)) {
            return new Response('Not found', 404);
        }

        return $asset;
    }
}
