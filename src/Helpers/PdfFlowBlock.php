<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Helpers;

/**
 * A heading, paragraph, list item or table row: cells next to each other that stay on one page.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Helpers
 */
final class PdfFlowBlock
{
    /**
     * @param list<PdfFlowCell> $cells
     * @param float     $size         Font size relative to the font size of the page
     * @param bool      $bold
     * @param float     $before       Space above in mm, ignored at the top of a page
     * @param float     $after        Space below in mm
     * @param float     $padding      Space between the content and the block's edges in mm
     * @param float     $line         Width of the line below in mm, 0 for none
     * @param bool      $keepWithNext Never leave this block alone at the bottom of a page
     * @param self|null $header       Table header, repeated when the block starts a new page
     */
    public function __construct(
        public readonly array $cells,
        public readonly float $size = 1.0,
        public readonly bool $bold = false,
        public readonly float $before = 0.0,
        public readonly float $after = 0.0,
        public readonly float $padding = 0.0,
        public readonly float $line = 0.0,
        public readonly bool $keepWithNext = false,
        public readonly ?self $header = null,
    ) {
    }

    /**
     * Returns the same block with other cells.
     *
     * @param list<PdfFlowCell> $cells
     * @return self
     */
    public function withCells(array $cells): self
    {
        return new self(
            $cells,
            $this->size,
            $this->bold,
            $this->before,
            $this->after,
            $this->padding,
            $this->line,
            $this->keepWithNext,
            $this->header
        );
    }
}
