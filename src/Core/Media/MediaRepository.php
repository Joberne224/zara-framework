<?php

declare(strict_types=1);

namespace Zara\Core\Media;

use Zara\Entity\AbstractRepository;

/**
 * @extends AbstractRepository<MediaAsset>
 */
final class MediaRepository extends AbstractRepository
{
    protected function entityClass(): string
    {
        return MediaAsset::class;
    }

    public function findOwned(int|string $id, int|string $ownerId): ?MediaAsset
    {
        $row = $this->query()
            ->where('id', '=', $id)
            ->where('owner_id', '=', (string) $ownerId)
            ->first();

        if ($row === null) {
            return null;
        }

        $asset = $this->hydrate($row);
        if (!$asset instanceof MediaAsset) {
            throw new \UnexpectedValueException('The media repository hydrated an unexpected entity type.');
        }

        return $asset;
    }
}
