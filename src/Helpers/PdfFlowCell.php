<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Helpers;

/**
 * A piece of HTML with a fixed position and width inside a PdfFlowBlock.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Helpers
 */
final class PdfFlowCell
{
    /**
     * @param string $html  Inline HTML
     * @param float  $x     Distance from the left edge of the content area in mm
     * @param float  $width Width in mm
     * @param string $align L, C, R or J
     */
    public function __construct(
        public readonly string $html,
        public readonly float $x,
        public readonly float $width,
        public readonly string $align = 'L',
    ) {
    }

    /**
     * Returns the same cell with other content.
     *
     * @param string $html
     * @return self
     */
    public function withHtml(string $html): self
    {
        return new self($html, $this->x, $this->width, $this->align);
    }
}
