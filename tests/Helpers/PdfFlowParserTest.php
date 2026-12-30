<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Tests\Helpers;

use Clesson\Silverstripe\PdfTemplates\Helpers\PdfFlowBlock;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfFlowCell;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfFlowParser;
use PHPUnit\Framework\TestCase;

/**
 * Turns HTML into blocks.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Tests
 */
class PdfFlowParserTest extends TestCase
{
    /** Numbers, letters and nested lists keep their markers and their order. */
    public function testLists(): void
    {
        $html = '<ol start="3"><li>c<ul><li>x</li></ul></li><li><p>d</p></li></ol><ol type="a"><li>e</li></ol>';

        self::assertSame([['3.', 'c'], ['–', 'x'], ['4.', 'd'], ['a)', 'e']], $this->texts($html));
    }

    /** Text without a block element is not lost, comments and scripts are. */
    public function testLooseTextBecomesParagraph(): void
    {
        $html = 'Grüße <b>€</b><!-- x --><script>y</script><div><h2>Titel</h2>Text</div>&amp;';

        self::assertSame([['Grüße <b>€</b>'], ['Titel'], ['Text'], ['&amp;']], $this->texts($html));
    }

    /** Plain text keeps its line breaks and characters. */
    public function testPlainText(): void
    {
        self::assertSame([["a<br>\nb"]], $this->texts("a\nb"));
    }

    /** Every row knows the header; the columns fill the width. */
    public function testTable(): void
    {
        $rows = '<thead><tr><th style="width: 25%">A</th><th style="width: 75%">B</th></tr></thead>'
            . '<tbody><tr><td><p>a</p><p>b</p></td><td align="right">1</td></tr><tr><td colspan="2">c</td></tr></tbody>';
        [$header, $row, $merged] = (new PdfFlowParser(100))->parse('<table>' . $rows . '</table>');

        self::assertTrue($header->keepWithNext);
        self::assertSame($header, $row->header);
        self::assertSame('a<br>b', $row->cells[0]->html);
        self::assertSame(['R', 25.0, 75.0], [$row->cells[1]->align, $row->cells[1]->x, $row->cells[1]->width]);
        self::assertSame(100.0, $merged->cells[0]->width);
    }

    /**
     * @return list<list<string>>
     */
    private function texts(string $html): array
    {
        return array_map(
            static fn(PdfFlowBlock $block): array => array_map(static fn(PdfFlowCell $cell): string => $cell->html, $block->cells),
            (new PdfFlowParser(100))->parse($html)
        );
    }
}
