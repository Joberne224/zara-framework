<?php

declare(strict_types=1);

namespace Zara\Core\Media;

use Throwable;
use Zara\Auth\Interfaces\IdentityInterface;
use Zara\Core\Files\Interfaces\FileInterface;
use Zara\Core\Files\Interfaces\FileManagerInterface;
use Zara\Core\Storage\DiskInterface;

final class MediaLibrary
{
    public function __construct(
        private readonly FileManagerInterface $files,
        private readonly DiskInterface $disk,
        private readonly MediaRepository $repository,
        private readonly MediaStorageConfig $config,
        private readonly MediaThumbnailer $thumbnailer,
    ) {
        $this->config->assertPrivate($this->disk);
    }

    public function store(FileInterface $upload, IdentityInterface $owner): MediaAsset
    {
        $extension = strtolower(pathinfo($upload->getName(), PATHINFO_EXTENSION));
        if ($upload->getSize() > $this->config->maxFileSize) {
            throw new \InvalidArgumentException('The uploaded file exceeds the configured media size limit.');
        }
        if ($extension === 'svg' && !$this->config->allowSvg) {
            throw new \InvalidArgumentException('SVG uploads are disabled for media storage.');
        }

        if (in_array($extension, ['jpg', 'jpeg', 'png', 'gif', 'webp'], true)) {
            $imageInfo = @getimagesize($upload->getTmpName());
            if (
                $imageInfo === false
                || !isset($imageInfo[0], $imageInfo[1])
                || $imageInfo[0] < 1
                || $imageInfo[1] < 1
            ) {
                throw new \InvalidArgumentException('Unable to read the uploaded image dimensions.');
            }

            if ($imageInfo[0] > intdiv($this->config->maxImagePixels, $imageInfo[1])) {
                throw new \InvalidArgumentException('The uploaded image exceeds the configured pixel limit.');
            }
        }

        $stored = $this->files->store($upload, $this->config->directory);
        $thumbnailPath = null;
        $dimensions = null;

        try {
            if (
                $this->config->createThumbnails
                && in_array($stored->mimeType, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)
            ) {
                $candidatePath = $this->config->directory . '/thumbnails/' . bin2hex(random_bytes(16)) . '.jpg';
                $dimensions = $this->thumbnailer->create(
                    $this->disk,
                    $stored->path,
                    $candidatePath,
                    $this->config->maxImagePixels,
                );
                if ($dimensions !== null) {
                    $thumbnailPath = $candidatePath;
                }
            }

            $asset = new MediaAsset();
            $asset->ownerId = (string) $owner->getId();
            $asset->path = $stored->path;
            $asset->originalName = $stored->originalName;
            $asset->mimeType = $stored->mimeType;
            $asset->size = $stored->size;
            $asset->sha256 = $stored->hash;
            $asset->width = $dimensions['width'] ?? null;
            $asset->height = $dimensions['height'] ?? null;
            $asset->thumbnailPath = $thumbnailPath;
            $asset->createdAt = date('Y-m-d H:i:s');

            $saved = $this->repository->save($asset);
            if (!$saved instanceof MediaAsset) {
                throw new \UnexpectedValueException('The entity manager returned an unexpected media record.');
            }

            return $saved;
        } catch (Throwable $exception) {
            $cleanupFailed = false;
            if ($thumbnailPath !== null) {
                $cleanupFailed = !$this->files->delete($thumbnailPath);
            }
            if (!$this->files->delete($stored->path)) {
                $cleanupFailed = true;
            }
            if ($cleanupFailed) {
                throw new \RuntimeException(
                    'Media storage failed and one or more uploaded files could not be removed.',
                    previous: $exception,
                );
            }

            throw $exception;
        }
    }

    public function findOwned(int|string $id, IdentityInterface $owner): ?MediaAsset
    {
        return $this->repository->findOwned($id, $owner->getId());
    }
}
