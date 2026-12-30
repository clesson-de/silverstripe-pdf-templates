<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Services;

use Clesson\Silverstripe\PdfTemplates\Helpers\HtmlSplitter;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfFlowBlock;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfFlowCell;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfTemplateDocument;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplatePage;
use Closure;
use WeakMap;

/**
 * Distributes blocks over as many pages as they need.
 *
 * TCPDF can break pages by itself, but it splits table rows, leaves headings alone at the bottom
 * of a page and knows nothing about the background of the next page.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Services
 */
class PdfFlowRenderer
{
    /** Height of a line relative to the font size. */
    private const LINE_HEIGHT = 1.35;

    /** A block that is higher than a page starts on the current page if this many mm are left. */
    private const MIN_REST = 20.0;

    /** Grey value of the lines in tables. */
    private const LINE_COLOR = 170;

    /**
     * The template page of the current page.
     */
    private PdfTemplatePage $page;

    /**
     * Current position in mm from the top of the page.
     */
    private float $y = 0.0;

    /**
     * Heights of the blocks measured so far.
     *
     * @var WeakMap<PdfFlowBlock, float>
     */
    private WeakMap $heights;

    /**
     * @param PdfTemplateDocument        $pdf        The document to write to
     * @param PdfTemplateDocument        $ruler      A document with one page and the same fonts, used for measuring
     * @param string                     $fontFamily
     * @param float                      $pageHeight Height of the pages in mm
     * @param Closure(): PdfTemplatePage $newPage    Adds a page to the document and returns its template page
     */
    public function __construct(
        private readonly PdfTemplateDocument $pdf,
        private readonly PdfTemplateDocument $ruler,
        private readonly string $fontFamily,
        private readonly float $pageHeight,
        private readonly Closure $newPage,
    ) {
        $this->heights = new WeakMap();
    }

    /**
     * Writes all blocks, starting on a new page.
     *
     * @param list<PdfFlowBlock> $blocks
     * @return void
     */
    public function render(array $blocks): void
    {
        $lineHeight = $this->pdf->getCellHeightRatio();
        $paddings = $this->pdf->getCellPaddings();
        foreach ([$this->pdf, $this->ruler] as $document) {
            $document->setCellHeightRatio(self::LINE_HEIGHT);
            $document->setCellPaddings(0, 0, 0, 0);
        }

        $this->startPage();
        foreach ($blocks as $index => $block) {
            $this->place($block, $this->requiredHeight($blocks, $index));
        }

        $this->pdf->setCellHeightRatio($lineHeight);
        $this->pdf->setCellPaddings($paddings['L'], $paddings['T'], $paddings['R'], $paddings['B']);
    }

    /**
     * Writes a block on the current page or, if there is not enough space, on the next one.
     *
     * @param PdfFlowBlock $block
     * @param float        $required Height that has to be free in mm
     * @return void
     */
    private function place(PdfFlowBlock $block, float $required): void
    {
        if (!$this->isTop()) {
            $this->y += $block->before;
            if ($required > $this->rest()) {
                $this->startPage($block->header);
            }
        }

        while ($this->height($block) > $this->rest()) {
            [$beginning, $remainder] = $this->split($block);
            if ($remainder === null) {
                break;
            }
            $this->draw($beginning);
            $this->startPage($block->header);
            $block = $remainder;
        }

        $this->draw($block);
        $this->y += $block->after;
    }

    /**
     * Returns the free height a block needs, including the blocks it must not be separated from.
     *
     * @param list<PdfFlowBlock> $blocks
     * @param int                $index
     * @return float
     */
    private function requiredHeight(array $blocks, int $index): float
    {
        $block = $blocks[$index];
        $height = $this->height($block);
        if ($height > $this->bottom() - (float) $this->page->MarginTop) {
            return self::MIN_REST;
        }
        if (!$block->keepWithNext || !isset($blocks[$index + 1])) {
            return $height;
        }

        return $height + $block->after + $blocks[$index + 1]->before + $this->requiredHeight($blocks, $index + 1);
    }

    /**
     * Splits a block that is higher than a page.
     *
     * @param PdfFlowBlock $block
     * @return array{PdfFlowBlock, PdfFlowBlock|null}
     */
    private function split(PdfFlowBlock $block): array
    {
        $limit = $this->rest() - 2 * $block->padding;
        $beginning = [];
        $remainder = [];
        foreach ($block->cells as $cell) {
            $fits = fn(string $html): bool => $this->cellHeight($cell->withHtml($html), $block) <= $limit;
            [$first, $second] = HtmlSplitter::split($cell->html, $fits);
            $beginning[] = $cell->withHtml($first);
            $remainder[] = $cell->withHtml($second);
        }
        $isComplete = array_filter($remainder, static fn(PdfFlowCell $cell): bool => $cell->html !== '') === [];

        return [$block->withCells($beginning), $isComplete ? null : $block->withCells($remainder)];
    }

    /**
     * Starts a new page and repeats the table header.
     *
     * @param PdfFlowBlock|null $header
     * @return void
     */
    private function startPage(?PdfFlowBlock $header = null): void
    {
        $fontSize = isset($this->page) ? $this->fontSize() : null;
        $this->page = ($this->newPage)();
        if ($fontSize !== $this->fontSize()) {
            $this->heights = new WeakMap();
        }
        $this->y = (float) $this->page->MarginTop;
        if ($header !== null && $this->height($header) < $this->rest() / 2) {
            $this->draw($header);
        }
    }

    /**
     * Writes a block at the current position.
     *
     * @param PdfFlowBlock $block
     * @return void
     */
    private function draw(PdfFlowBlock $block): void
    {
        $left = (float) $this->page->MarginLeft;
        foreach ($block->cells as $cell) {
            $this->write($this->pdf, $cell, $block, $left + $cell->x, $this->y + $block->padding);
        }
        $this->y += $this->height($block);
        if ($block->line <= 0.0 || $block->cells === []) {
            return;
        }

        $last = $block->cells[count($block->cells) - 1];
        $this->pdf->SetDrawColor(self::LINE_COLOR, self::LINE_COLOR, self::LINE_COLOR);
        $this->pdf->SetLineWidth($block->line);
        $this->pdf->Line($left + $block->cells[0]->x, $this->y, $left + $last->x + $last->width, $this->y);
    }

    /**
     * Returns the height of a block without the space above and below.
     *
     * @param PdfFlowBlock $block
     * @return float
     */
    private function height(PdfFlowBlock $block): float
    {
        return $this->heights[$block] ??= 2 * $block->padding
            + max(0.0, ...array_map(fn(PdfFlowCell $cell): float => $this->cellHeight($cell, $block), $block->cells));
    }

    /**
     * Measures a cell by writing it to the other document.
     *
     * @param PdfFlowCell  $cell
     * @param PdfFlowBlock $block
     * @return float
     */
    private function cellHeight(PdfFlowCell $cell, PdfFlowBlock $block): float
    {
        return $this->write($this->ruler, $cell, $block, 0.0, 0.0);
    }

    /**
     * Writes a cell and returns its height.
     *
     * @param PdfTemplateDocument $pdf
     * @param PdfFlowCell         $cell
     * @param PdfFlowBlock        $block
     * @param float               $x
     * @param float               $y
     * @return float
     */
    private function write(PdfTemplateDocument $pdf, PdfFlowCell $cell, PdfFlowBlock $block, float $x, float $y): float
    {
        if ($cell->html === '') {
            return 0.0;
        }

        $pdf->SetFont($this->fontFamily, $block->bold ? 'B' : '', $this->fontSize() * $block->size);
        // TCPDF reads 0 as "current position"
        $x = max(0.01, $x);
        $y = max(0.01, $y);
        $pdf->writeHTMLCell($cell->width, 0, $x, $y, $cell->html, 0, 1, false, true, $cell->align, true);

        return (float) $pdf->GetY() - $y;
    }

    /**
     * Returns the font size of the current page in pt.
     *
     * @return int
     */
    private function fontSize(): int
    {
        return (int) $this->page->FontSize > 0 ? (int) $this->page->FontSize : PdfCreator::DEFAULT_FONT_SIZE;
    }

    /**
     * Returns whether nothing has been written to the current page yet.
     *
     * @return bool
     */
    private function isTop(): bool
    {
        return $this->y <= (float) $this->page->MarginTop;
    }

    /**
     * Returns the lower edge of the content area in mm from the top.
     *
     * @return float
     */
    private function bottom(): float
    {
        return $this->pageHeight - (float) $this->page->MarginBottom;
    }

    /**
     * Returns the free height on the current page.
     *
     * @return float
     */
    private function rest(): float
    {
        return $this->bottom() - $this->y;
    }
}
