<?php

namespace App\Support;

/**
 * Makes an image one an agent can look at: scaled down until it fits the longest side and the file size an agent
 * can take, and converted to PNG when it has another type than agents read. Images that already fit are left as they are.
 */
class ImageFit
{
    /** Longest side in pixels; larger images gain an agent nothing. */
    public const MAX_SIDE = 1568;

    /** Image types an agent can look at; other images are converted to PNG. */
    protected const TYPES = ['image/png', 'image/jpeg', 'image/gif', 'image/webp'];

    /** Largest file in bytes. */
    public const MAX_BYTES = 4 * 1024 * 1024;

    /**
     * @return array{0: string, 1: string}|null the image file and its type, or null when the file isn't an image that can be read
     */
    public static function fit(string $file, int $maxSide = self::MAX_SIDE, int $maxBytes = self::MAX_BYTES): ?array
    {
        $size = @getimagesizefromstring($file);
        if (!$size) {
            return null;
        }
        [$width, $height] = $size;
        if (max($width, $height) <= $maxSide && strlen($file) <= $maxBytes && in_array($size['mime'], self::TYPES, true)) {
            return [$file, $size['mime']];
        }

        $image = @imagecreatefromstring($file);
        if (!$image) {
            return null;
        }

        $scale = min(1, $maxSide / max($width, $height));
        do {
            $resized = imagescale($image, max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)), IMG_BICUBIC);
            imagealphablending($resized, false);
            imagesavealpha($resized, true);
            ob_start();
            imagepng($resized, null, 9);
            $png = ob_get_clean();
            $fits = strlen($png) <= $maxBytes || max(imagesx($resized), imagesy($resized)) === 1;
            $scale *= 0.75;
        } while (!$fits);

        return [$png, 'image/png'];
    }
}
