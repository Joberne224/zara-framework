<?php

declare(strict_types=1);

namespace Zara\Core\Media;

use Zara\Entity\Attribute\Column;
use Zara\Entity\Attribute\Id;
use Zara\Entity\Attribute\Table;

#[Table('media_assets')]
final class MediaAsset
{
    public function __construct(
        #[Id('id')]
        public readonly ?int $id = null,
        #[Column('owner_id')]
        public readonly string $ownerId = '',
        #[Column('path')]
        public readonly string $path = '',
        #[Column('original_name')]
        public readonly string $originalName = '',
        #[Column('mime_type')]
        public readonly string $mimeType = '',
        #[Column('size')]
        public readonly int $size = 0,
        #[Column('sha256')]
        public readonly string $sha256 = '',
        #[Column('width')]
        public readonly ?int $width = null,
        #[Column('height')]
        public readonly ?int $height = null,
        #[Column('thumbnail_path')]
        public readonly ?string $thumbnailPath = null,
        #[Column('created_at')]
        public readonly string $createdAt = '',
    ) {
    }
}
