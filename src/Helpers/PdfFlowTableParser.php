<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Helpers;

use DOMElement;

/**
 * Turns an HTML table into one block per row.
 *
 * Column widths come from the cells of the first row (width in percent) or from the length of
 * the texts. Merged columns are supported, merged rows are not.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Helpers
 */
class PdfFlowTableParser
{
    /** Font size relative to the text. */
    private const SIZE = 0.9;

    /** Space between two columns in mm. */
    private const GAP = 3.0;

    /** Texts longer than this do not make a column wider. */
    private const MAX_LENGTH = 60;

    /**
     * @param float $width Width of the table in mm
     * @param float $x     Distance from the left edge of the content area in mm
     */
    public function __construct(private readonly float $width, private readonly float $x = 0.0)
    {
    }

    /**
     * Returns the horizontal alignment set by the align attribute or the style.
     *
     * @param DOMElement $element
     * @return string L, C, R or J
     */
    public static function alignment(DOMElement $element): string
    {
        preg_match('/text-align:\s*(\w+)/i', $element->getAttribute('style'), $match);
        $align = strtolower($match[1] ?? $element->getAttribute('align'));

        return ['center' => 'C', 'right' => 'R', 'end' => 'R', 'justify' => 'J'][$align] ?? 'L';
    }

    /**
     * Returns the rows of the table. Every row knows the header, so it can be repeated.
     *
     * @param DOMElement $table
     * @return list<PdfFlowBlock>
     */
    public function parse(DOMElement $table): array
    {
        $rows = $this->rows($table);
        $widths = $this->columnWidths($rows);
        $blocks = [];
        $header = null;
        foreach ($rows as $index => $cells) {
            $isHeader = $header === null && $index === 0 && $this->isHeader($cells);
            $last = $index === count($rows) - 1;
            $blocks[] = $this->row($cells, $widths, $isHeader, $last, $header);
            $header = $isHeader ? $blocks[0] : $header;
        }

        return $blocks;
    }

    /**
     * Returns the cells of all rows, without those of nested tables.
     *
     * @param DOMElement $table
     * @return list<list<DOMElement>>
     */
    private function rows(DOMElement $table): array
    {
        $rows = [];
        foreach ($table->childNodes as $child) {
            if (in_array($child->nodeName, ['thead', 'tbody', 'tfoot'], true)) {
                array_push($rows, ...$this->rows($child));
            } elseif ($child->nodeName === 'tr') {
                $rows[] = array_values(array_filter(
                    iterator_to_array($child->childNodes),
                    static fn($node): bool => in_array($node->nodeName, ['td', 'th'], true)
                ));
            }
        }

        return array_values(array_filter($rows));
    }

    /**
     * Returns whether a row only consists of header cells.
     *
     * @param list<DOMElement> $cells
     * @return bool
     */
    private function isHeader(array $cells): bool
    {
        return $cells[0]->parentNode?->parentNode?->nodeName === 'thead'
            || array_filter($cells, static fn(DOMElement $cell): bool => $cell->nodeName !== 'th') === [];
    }

    /**
     * Builds the block of a row.
     *
     * @param list<DOMElement>  $cells
     * @param list<float>       $widths
     * @param bool              $isHeader
     * @param bool              $last
     * @param PdfFlowBlock|null $header
     * @return PdfFlowBlock
     */
    private function row(array $cells, array $widths, bool $isHeader, bool $last, ?PdfFlowBlock $header): PdfFlowBlock
    {
        return new PdfFlowBlock(
            $this->cells($cells, $widths, $isHeader),
            self::SIZE,
            $isHeader,
            after: $last ? 4.0 : 0.0,
            padding: 1.3,
            line: $isHeader ? 0.35 : 0.15,
            keepWithNext: $isHeader && !$last,
            header: $header
        );
    }

    /**
     * Places the cells of a row next to each other. The last column ends at the edge of the table.
     *
     * @param list<DOMElement> $elements
     * @param list<float>      $widths
     * @param bool             $isHeader
     * @return list<PdfFlowCell>
     */
    private function cells(array $elements, array $widths, bool $isHeader): array
    {
        $cells = [];
        $column = 0;
        foreach ($elements as $element) {
            $x = $this->x + (float) array_sum(array_slice($widths, 0, $column));
            $width = (float) array_sum(array_slice($widths, $column, $this->span($element)));
            $column += $this->span($element);
            $gap = $column < count($widths) ? self::GAP : 0.0;
            $html = $this->content($element);
            $html = $element->nodeName === 'th' && !$isHeader ? '<b>' . $html . '</b>' : $html;
            $cells[] = new PdfFlowCell($html, $x, $width - $gap, self::alignment($element));
        }

        return $cells;
    }

    /**
     * Returns the content of a cell. Paragraphs become lines, their spacing would make the rows uneven.
     *
     * @param DOMElement $cell
     * @return string
     */
    private function content(DOMElement $cell): string
    {
        $html = '';
        foreach ($cell->childNodes as $node) {
            $html .= (string) $cell->ownerDocument?->saveHTML($node);
        }
        $html = (string) preg_replace(['~</p>\s*<p\b[^>]*>~i', '~</?p\b[^>]*>~i'], ['<br>', ''], trim($html));

        return trim($html);
    }

    /**
     * Returns the width of every column in mm.
     *
     * @param list<list<DOMElement>> $rows
     * @return list<float>
     */
    private function columnWidths(array $rows): array
    {
        $weights = $this->givenWidths($rows[0] ?? []) ?: $this->textLengths($rows);
        $sum = array_sum($weights);

        return array_map(fn(float $weight): float => $this->width * $weight / $sum, $weights);
    }

    /**
     * Returns the widths of the first row, or nothing unless every cell has one in percent.
     *
     * @param list<DOMElement> $cells
     * @return list<float>
     */
    private function givenWidths(array $cells): array
    {
        $widths = [];
        foreach ($cells as $cell) {
            $source = 'width:' . $cell->getAttribute('width') . ';' . $cell->getAttribute('style');
            if ($this->span($cell) > 1 || preg_match('/(?<![\w-])width:\s*([\d.]+)%/i', $source, $match) !== 1 || (float) $match[1] <= 0) {
                return [];
            }
            $widths[] = (float) $match[1];
        }

        return $widths;
    }

    /**
     * Returns the length of the longest text of every column.
     *
     * @param list<list<DOMElement>> $rows
     * @return list<float>
     */
    private function textLengths(array $rows): array
    {
        $lengths = [];
        foreach ($rows as $cells) {
            $column = 0;
            foreach ($cells as $cell) {
                $span = $this->span($cell);
                $length = $span > 1 ? 0 : min(self::MAX_LENGTH, mb_strlen(trim($cell->textContent)));
                for ($end = $column + $span; $column < $end; $column++) {
                    $lengths[$column] = (float) max($lengths[$column] ?? 6, $length);
                }
            }
        }

        return $lengths;
    }

    /**
     * Returns the number of columns a cell covers.
     *
     * @param DOMElement $cell
     * @return int
     */
    private function span(DOMElement $cell): int
    {
        return min(50, max(1, (int) $cell->getAttribute('colspan')));
    }
}
