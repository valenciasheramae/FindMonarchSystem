<?php

namespace App\Support;

/**
 * Pure-PHP PNG generator (using built-in zlib) for a blank light-gray reference grid background.
 * Avoids requiring the GD extension for optional deletable [SAMPLE DATA] test floors.
 */
final class SampleGridPngGenerator
{
    /**
     * Generate raw PNG bytes for an RGB grid image.
     */
    public static function generate(int $width = 1000, int $height = 700, int $minorStep = 50, int $majorStep = 100): string
    {
        $rawScanlines = '';

        for ($y = 0; $y < $height; $y++) {
            $row = "\x00"; // PNG filter type 0 (None)
            $isMajorY = ($y % $majorStep) === 0;
            $isMinorY = ! $isMajorY && ($y % $minorStep) === 0;

            for ($x = 0; $x < $width; $x++) {
                $isMajorX = ($x % $majorStep) === 0;
                $isMinorX = ! $isMajorX && ($x % $minorStep) === 0;

                if ($isMajorX || $isMajorY) {
                    $row .= "\x94\xa3\xb8"; // #94a3b8
                } elseif ($isMinorX || $isMinorY) {
                    $row .= "\xe2\xe8\xf0"; // #e2e8f0
                } else {
                    $row .= "\xf8\xfa\xfc"; // #f8fafc
                }
            }

            $rawScanlines .= $row;
        }

        $ihdr = pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0);
        $idat = gzcompress($rawScanlines, 6);

        return "\x89PNG\r\n\x1a\n"
            .self::chunk('IHDR', $ihdr)
            .self::chunk('IDAT', $idat)
            .self::chunk('IEND', '');
    }

    private static function chunk(string $type, string $data): string
    {
        $crc = crc32($type.$data);

        return pack('N', strlen($data)).$type.$data.pack('N', $crc);
    }
}
