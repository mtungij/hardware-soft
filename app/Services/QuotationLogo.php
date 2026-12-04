<?php

namespace App\Services;

use Illuminate\Support\Facades\Storage;

final class QuotationLogo
{
    public function load(?string $path): ?array
    {
        if (! function_exists('imagecreatefromstring') || ! $path || ! preg_match('~^(?:[\pL\pN_ .-]+/)*[\pL\pN_ .-]+$~uD', $path)
            || array_intersect(explode('/', $path), ['.', '..'])) {
            return null;
        }

        $disk = Storage::disk('public');
        $root = realpath($disk->path(''));
        $local = realpath($disk->path($path));
        if (! $root || ! $local || ! str_starts_with($local, $root.DIRECTORY_SEPARATOR) || ! is_file($local) || ! is_readable($local)) {
            return null;
        }

        $bytes = @file_get_contents($local, false, null, 0, 2 * 1024 * 1024 + 1);
        if ($bytes === false || strlen($bytes) > 2 * 1024 * 1024) {
            return null;
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_GIF, IMAGETYPE_WEBP, IMAGETYPE_BMP], true)
            || $info[0] < 1 || $info[1] < 1 || $info[0] > 10000 || $info[1] > 10000 || $info[0] * $info[1] > 10_000_000) {
            return null;
        }
        $image = @imagecreatefromstring($bytes);
        if (! $image) {
            return null;
        }
        $scale = min(1, 480 / $info[0], 220 / $info[1]);
        $width = max(1, (int) round($info[0] * $scale));
        $height = max(1, (int) round($info[1] * $scale));
        $canvas = imagecreatetruecolor($width, $height);
        imagealphablending($canvas, false);
        imagesavealpha($canvas, true);
        imagefilledrectangle($canvas, 0, 0, $width - 1, $height - 1, imagecolorallocatealpha($canvas, 255, 255, 255, 127));
        imagecopyresampled($canvas, $image, 0, 0, 0, 0, $width, $height, $info[0], $info[1]);
        ob_start();
        try {
            imagepng($canvas);
            $png = ob_get_contents();
        } finally {
            ob_end_clean();
        }

        $scale = min(45 / $width, 19 / $height);

        return [
            'src' => 'data:image/png;base64,'.base64_encode($png),
            'width' => round($width * $scale, 2), 'height' => round($height * $scale, 2),
        ];
    }
}
