<?php

declare(strict_types=1);

namespace Zara\Core\Media;

use RuntimeException;
use Zara\Core\Storage\DiskInterface;

final class MediaThumbnailer
{
    /**
     * @return array{width:int,height:int}|null Null means thumbnailing is unavailable (for example, GD is not installed).
     */
    public function create(
        DiskInterface $disk,
        string $sourcePath,
        string $thumbnailPath,
        int $maxPixels,
    ): ?array {
        if (
            !function_exists('imagecreatefromstring')
            || !function_exists('imagecreatetruecolor')
            || !function_exists('imagecopyresampled')
            || !function_exists('imagejpeg')
        ) {
            return null;
        }

        $contents = $disk->read($sourcePath);
        $imageInfo = @getimagesizefromstring($contents);
        if ($imageInfo === false || $imageInfo[0] < 1 || $imageInfo[1] < 1) {
            throw new RuntimeException('The uploaded image could not be decoded for thumbnailing.');
        }
        if ($imageInfo[0] * $imageInfo[1] > $maxPixels) {
            throw new RuntimeException('The uploaded image exceeds the configured pixel limit.');
        }

        $source = @imagecreatefromstring($contents);
        if ($source === false) {
            throw new RuntimeException('The uploaded image could not be decoded for thumbnailing.');
        }

        $scale = min(1, 400 / max($imageInfo[0], $imageInfo[1]));
        $width = max(1, (int) round($imageInfo[0] * $scale));
        $height = max(1, (int) round($imageInfo[1] * $scale));
        $thumbnail = imagecreatetruecolor($width, $height);
        if ($thumbnail === false) {
            throw new RuntimeException('Unable to allocate the thumbnail image.');
        }

        if (!imagecopyresampled(
            $thumbnail,
            $source,
            0,
            0,
            0,
            0,
            $width,
            $height,
            $imageInfo[0],
            $imageInfo[1],
        )) {
            throw new RuntimeException('Unable to resize the uploaded image.');
        }

        ob_start();
        $encoded = imagejpeg($thumbnail, null, 85);
        $thumbnailContents = ob_get_clean();
        if (!$encoded || $thumbnailContents === false || $thumbnailContents === '') {
            throw new RuntimeException('Unable to encode the thumbnail image.');
        }

        $disk->write($thumbnailPath, $thumbnailContents);

        return ['width' => $imageInfo[0], 'height' => $imageInfo[1]];
    }
}
