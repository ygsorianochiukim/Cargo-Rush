<?php

declare(strict_types=1);

namespace App\Domain\Marketing\Services;

final class TruckPanelLogo
{
    /**
     * Place the decal between two vertical edges. Each edge has its own top
     * and height so the decal can follow the panel's perspective.
     *
     * @param  array{int, int, int, int, int, int}  $panel
     */
    public function blend(string $photoBytes, array $panel): string
    {
        abort_unless(extension_loaded('gd'), 502, 'Install PHP GD to place the truck logo on marketing photos.');
        [$left, $right, $leftTop, $rightTop, $leftHeight, $rightHeight] = $panel;
        $width = $right - $left;
        $photo = imagecreatefromstring($photoBytes);
        $artwork = imagecreatefrompng(resource_path(MarketingBrand::TRUCK_LOGO));
        abort_if($photo === false || $artwork === false, 502, 'The truck photo or logo could not be read.');

        $height = max($leftHeight, $rightHeight);
        $logo = imagescale($artwork, $width, $height, IMG_BILINEAR_FIXED);
        abort_if($logo === false, 502, 'The truck logo could not be resized.');

        for ($column = 0; $column < $width; $column++) {
            $fraction = $column / ($width - 1);
            $top = $leftTop + $fraction * ($rightTop - $leftTop);
            $columnHeight = $leftHeight + $fraction * ($rightHeight - $leftHeight);
            $x = $left + $column;

            for ($y = (int) ceil($top); $y < $top + $columnHeight; $y++) {
                $sourceRow = min($height - 1, ($y - $top) * $height / $columnHeight);
                $firstRow = (int) floor($sourceRow);
                $weight = $sourceRow - $firstRow;
                $firstInk = imagecolorat($logo, $column, $firstRow);
                $secondInk = imagecolorat($logo, $column, min($firstRow + 1, $height - 1));
                $firstAlpha = (1 - ($firstInk >> 24) / 127) * (1 - $weight);
                $secondAlpha = (1 - ($secondInk >> 24) / 127) * $weight;
                $alpha = $firstAlpha + $secondAlpha;
                if ($alpha <= 0) {
                    continue;
                }

                $paint = imagecolorat($photo, $x, $y);
                $brightness = (0.2126 * (($paint >> 16) & 255)
                    + 0.7152 * (($paint >> 8) & 255) + 0.0722 * ($paint & 255));
                $lighting = max(0.45, min(1.15, $brightness / 205));

                $color = 0;
                foreach ([16, 8, 0] as $shift) {
                    $panelColor = ($paint >> $shift) & 255;
                    $pigment = (($firstInk >> $shift) & 255) * $firstAlpha + (($secondInk >> $shift) & 255) * $secondAlpha;
                    $channel = (int) round($panelColor + 0.9 * ($pigment * $lighting - $alpha * $panelColor));
                    $color |= min(255, $channel) << $shift;
                }
                imagesetpixel($photo, $x, $y, $color);
            }
        }

        ob_start();
        try {
            $saved = imagejpeg($photo, null, 95);
            $bytes = ob_get_contents();
        } finally {
            ob_end_clean();
        }
        abort_unless($saved && filled($bytes), 502, 'The branded truck photo could not be saved.');

        return $bytes;
    }
}
