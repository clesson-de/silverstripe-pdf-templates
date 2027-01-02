<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Helpers;

/**
 * Fills the content area of a page with placeholders for headings, texts and images.
 *
 * The blocks look like a page that is still loading: bars instead of text, a plain area instead of an
 * image. They show where content is printed without pretending to be content.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Helpers
 */
class PdfPlaceholderLayout
{
    /** A short, thick bar. */
    private const HEADING = 'heading';

    /** Some thin bars of different length. */
    private const TEXT = 'text';

    /** A large area. */
    private const IMAGE = 'image';

    /** Order of the blocks, repeated until the area is full. */
    private const SEQUENCE = [self::HEADING, self::TEXT, self::IMAGE, self::TEXT, self::TEXT];

    /** Bars of each block: part of the width, height and distance to the next bar, for a page 210 mm wide. */
    private const BARS = [
        self::HEADING => [[0.5, 8.0, 7.0]],
        self::TEXT => [[1.0, 4.0, 5.0], [0.93, 4.0, 5.0], [0.98, 4.0, 5.0], [0.6, 4.0, 11.0]],
        self::IMAGE => [[1.0, 42.0, 11.0]],
    ];

    /**
     * Returns the rectangles that fit into the area, all values in mm.
     *
     * @param float $x      Left edge of the area
     * @param float $y      Top edge of the area
     * @param float $width  Width of the area
     * @param float $height Height of the area
     * @param float $scale  Size of the bars, 1.0 for a page 210 mm wide
     * @param int   $start  Block to start with, so that facing pages differ
     * @return list<array{x: float, y: float, width: float, height: float}>
     */
    public static function rectangles(float $x, float $y, float $width, float $height, float $scale, int $start = 0): array
    {
        if ($width <= 0 || $height <= 0 || $scale <= 0) {
            return [];
        }

        $rectangles = [];
        $bottom = $y + $height;
        for ($block = $start; ; $block++) {
            foreach (self::BARS[self::SEQUENCE[$block % count(self::SEQUENCE)]] as [$part, $bar, $gap]) {
                if ($y + $bar * $scale > $bottom) {
                    return $rectangles;
                }
                $rectangles[] = ['x' => $x, 'y' => $y, 'width' => $width * $part, 'height' => $bar * $scale];
                $y += ($bar + $gap) * $scale;
            }
        }
    }
}
