<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Helpers;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Turns HTML into a flat list of blocks that can be distributed over several pages.
 *
 * Block elements are headings, paragraphs, lists, tables and rules. Everything inside them is
 * kept as inline HTML and rendered by TCPDF. Other block elements only group their content.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Helpers
 */
class PdfFlowParser
{
    /** Font sizes of the headings relative to the text. */
    private const HEADINGS = ['h1' => 1.6, 'h2' => 1.2, 'h3' => 1.1, 'h4' => 1.0, 'h5' => 1.0, 'h6' => 1.0];

    /** Elements that only group other blocks. */
    private const GROUPS = ['div', 'section', 'article', 'main', 'header', 'footer', 'blockquote', 'figure', 'address', 'dl', 'dt', 'dd'];

    /** Indentation of list items in mm. */
    private const INDENT = 7.0;

    /** Bullet of an unordered list. */
    private const BULLET = '–';

    /**
     * @param float $width Width of the content area in mm
     */
    public function __construct(private readonly float $width)
    {
    }

    /**
     * Parses HTML or plain text.
     *
     * @param string $html
     * @return list<PdfFlowBlock>
     */
    public function parse(string $html): array
    {
        if ($html === strip_tags($html) && !str_contains($html, '&')) {
            $html = nl2br(htmlspecialchars($html, ENT_NOQUOTES));
        }

        $document = new DOMDocument();
        $errors = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8"><html><body>' . $html . '</body></html>');
        libxml_clear_errors();
        libxml_use_internal_errors($errors);
        $body = $document->getElementsByTagName('body')->item(0);

        return $body ? $this->children($body, 0.0) : [];
    }

    /**
     * Collects the blocks of an element; text between blocks becomes a paragraph.
     *
     * @param DOMNode $parent
     * @param float   $indent Indentation in mm
     * @return list<PdfFlowBlock>
     */
    private function children(DOMNode $parent, float $indent): array
    {
        $blocks = [];
        $inline = '';
        foreach ($parent->childNodes as $node) {
            if (!$this->isBlock($node)) {
                $inline .= $this->outerHtml($node);
                continue;
            }
            array_push($blocks, ...$this->paragraph($inline, $indent), ...$this->element($node, $indent));
            $inline = '';
        }

        return [...$blocks, ...$this->paragraph($inline, $indent)];
    }

    /**
     * Returns the blocks of a single block element.
     *
     * @param DOMElement $element
     * @param float      $indent
     * @return list<PdfFlowBlock>
     */
    private function element(DOMElement $element, float $indent): array
    {
        $name = $element->nodeName;
        if (isset(self::HEADINGS[$name])) {
            return $this->heading($element, $indent);
        }

        return match ($name) {
            'p' => $this->paragraph($this->innerHtml($element), $indent, $this->align($element)),
            'ul', 'ol' => $this->listItems($element, $indent),
            'table' => (new PdfFlowTableParser($this->width - $indent, $indent))->parse($element),
            'hr' => [new PdfFlowBlock([new PdfFlowCell('', $indent, $this->width - $indent)], after: 3.0, padding: 1.0, line: 0.15)],
            default => $this->children($element, $indent + ($name === 'blockquote' ? self::INDENT : 0.0)),
        };
    }

    /**
     * Returns a heading that stays with the block below.
     *
     * @param DOMElement $element
     * @param float      $indent
     * @return list<PdfFlowBlock>
     */
    private function heading(DOMElement $element, float $indent): array
    {
        $size = self::HEADINGS[$element->nodeName];
        $cell = new PdfFlowCell($this->innerHtml($element), $indent, $this->width - $indent, $this->align($element));

        return [new PdfFlowBlock([$cell], $size, true, 4.0 * $size, 1.5 * $size, keepWithNext: true)];
    }

    /**
     * Returns a paragraph, or nothing when the HTML has no content.
     *
     * @param string $html
     * @param float  $indent
     * @param string $align
     * @return list<PdfFlowBlock>
     */
    private function paragraph(string $html, float $indent, string $align = 'L'): array
    {
        $html = trim($html);
        if ($html === '') {
            return [];
        }

        return [new PdfFlowBlock([new PdfFlowCell($html, $indent, $this->width - $indent, $align)], after: 2.2)];
    }

    /**
     * Returns the items of a list, including nested lists.
     *
     * @param DOMElement $list
     * @param float      $indent
     * @return list<PdfFlowBlock>
     */
    private function listItems(DOMElement $list, float $indent): array
    {
        $blocks = [];
        $number = (int) ($list->getAttribute('start') ?: 1);
        foreach ($list->childNodes as $item) {
            if (!$item instanceof DOMElement) {
                continue;
            }
            // Some editors place nested lists next to the items instead of inside them
            $isItem = $item->nodeName === 'li';
            array_push($blocks, ...($isItem
                ? $this->listItem($item, $this->marker($list, $number++), $indent)
                : $this->element($item, $indent + self::INDENT)));
        }

        return $blocks;
    }

    /**
     * Places the marker in front of the first block of a list item.
     *
     * @param DOMElement $item
     * @param string     $marker
     * @param float      $indent
     * @return list<PdfFlowBlock>
     */
    private function listItem(DOMElement $item, string $marker, float $indent): array
    {
        $blocks = $this->children($item, $indent + self::INDENT);
        $markerCell = new PdfFlowCell($marker, $indent, self::INDENT);
        $first = $blocks[0] ?? null;
        if ($first === null || $first->cells[0]->x <= $indent || count($first->cells) > 1) {
            return [new PdfFlowBlock([$markerCell], after: 1.4, keepWithNext: $first !== null), ...$blocks];
        }

        $blocks[0] = new PdfFlowBlock(
            [$markerCell, ...$first->cells],
            $first->size,
            $first->bold,
            after: 1.4,
            keepWithNext: count($blocks) > 1
        );

        return $blocks;
    }

    /**
     * Returns the number, letter or bullet of a list item.
     *
     * @param DOMElement $list
     * @param int        $number
     * @return string
     */
    private function marker(DOMElement $list, int $number): string
    {
        if ($list->nodeName === 'ul') {
            return self::BULLET;
        }

        $type = $list->getAttribute('type');
        $style = $list->getAttribute('style');

        return match (true) {
            $number > 26 || $number < 1 => $number . '.',
            $type === 'a' || preg_match('/lower-(alpha|latin)/', $style) === 1 => chr(96 + $number) . ')',
            $type === 'A' || preg_match('/upper-(alpha|latin)/', $style) === 1 => chr(64 + $number) . ')',
            default => $number . '.',
        };
    }

    /**
     * Returns the horizontal alignment of an element.
     *
     * @param DOMElement $element
     * @return string
     */
    private function align(DOMElement $element): string
    {
        return PdfFlowTableParser::alignment($element);
    }

    /**
     * Returns whether the node starts a new block.
     *
     * @param DOMNode $node
     * @return bool
     */
    private function isBlock(DOMNode $node): bool
    {
        return $node instanceof DOMElement && (
            isset(self::HEADINGS[$node->nodeName])
            || in_array($node->nodeName, ['p', 'ul', 'ol', 'table', 'hr', ...self::GROUPS], true)
        );
    }

    /**
     * Returns the HTML of a node including its own tag; comments, scripts and styles are left out.
     *
     * @param DOMNode $node
     * @return string
     */
    private function outerHtml(DOMNode $node): string
    {
        $skip = $node->nodeType === XML_COMMENT_NODE || in_array($node->nodeName, ['script', 'style'], true);

        return $skip ? '' : (string) $node->ownerDocument?->saveHTML($node);
    }

    /**
     * Returns the HTML inside an element.
     *
     * @param DOMElement $element
     * @return string
     */
    private function innerHtml(DOMElement $element): string
    {
        return trim(implode('', array_map($this->outerHtml(...), iterator_to_array($element->childNodes))));
    }
}
