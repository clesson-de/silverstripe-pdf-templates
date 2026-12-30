<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Tests\Services;

use Clesson\Silverstripe\PdfTemplates\Constants\PdfPageType;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfTemplateDocument;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplate;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplatePage;
use Clesson\Silverstripe\PdfTemplates\Services\PdfCreator;
use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;

/**
 * Renders real PDF files with the bundled fonts and a background PDF.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Tests
 */
class PdfCreatorTest extends SapphireTest
{
    protected $usesDatabase = true;

    private string $path = '';

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('PdfCreatorTest');
        $this->path = (string) tempnam(sys_get_temp_dir(), 'pdf_creator_test_');
    }

    protected function tearDown(): void
    {
        @unlink($this->path);
        TestAssetStore::reset();
        parent::tearDown();
    }

    /** The background is imported and not silently left out. */
    public function testBackgroundIsPartOfThePdf(): void
    {
        $template = $this->template($this->pdfFile('Letterhead'));
        PdfCreator::create($template)->addContent('<p>Content</p>')->save($this->path);
        $pdf = (string) file_get_contents($this->path);

        self::assertStringStartsWith('%PDF-', $pdf);
        self::assertMatchesRegularExpression('~/\w+ Do\b~', $this->uncompressed($pdf));
    }

    /** An unreadable background must not prevent the document itself. */
    public function testBrokenBackgroundIsSkipped(): void
    {
        Injector::inst()->registerService(new NullLogger(), LoggerInterface::class);
        $file = File::create();
        $file->setFromString('not a pdf', 'broken.pdf');
        $file->write();

        PdfCreator::create($this->template($file))->addContent('Content')->save($this->path);

        self::assertStringStartsWith('%PDF-', (string) file_get_contents($this->path));
    }

    /** TCPDF 7 loses the text behind a page break after an <hr> with a size. */
    public function testRulesWithSizeDoNotSwallowText(): void
    {
        $pdf = new PdfTemplateDocument();
        $pdf->AddPage();
        $pdf->writeHTML('<hr height="2" />' . str_repeat('<p>Marker</p>', 80));

        self::assertSame(80, substr_count($this->uncompressed($pdf->Output('', 'S')), 'Marker'));
    }

    /** All families documented in the README work without generated fonts. */
    public function testBundledFontsAreAvailableInHtml(): void
    {
        $html = '';
        foreach (['helvetica', 'times', 'courier', 'dejavusans', 'inter'] as $family) {
            $html .= '<p style="font-family: ' . $family . '">a <b>b</b> <i>i</i> <b><i>bi</i></b></p>';
        }
        PdfCreator::create($this->template(null))->addContent($html)->save($this->path);
        $pdf = (string) file_get_contents($this->path);

        foreach (['Helvetica-BoldOblique', 'Times-BoldItalic', 'Courier-BoldOblique', 'DejaVuSans-BoldOblique', 'Inter-BoldItalic'] as $font) {
            self::assertStringContainsString($font, $pdf);
        }
    }

    /** Long content continues on further pages, each with the background, and nothing is lost. */
    public function testFlowingContentUsesSeveralPages(): void
    {
        $html = '';
        for ($number = 1; $number <= 120; $number++) {
            $html .= '<h2>Heading</h2><p>Paragraph' . $number . 'End ' . str_repeat('word ', 30) . '</p>';
        }
        PdfCreator::create($this->template($this->pdfFile('Letterhead')))->addFlowingContent($html)->save($this->path);
        $pages = $this->pages();

        self::assertGreaterThan(5, count($pages));
        foreach ($pages as $page) {
            self::assertMatchesRegularExpression('~/\w+ Do\b~', $page);
            // A heading never stands alone at the bottom of a page
            self::assertGreaterThan(strrpos($page, 'Heading'), strrpos($page, 'Paragraph'));
        }
        self::assertSame(120, preg_match_all('/Paragraph\d+End/', implode('', $pages)));
    }

    /** The header is repeated and every row stays complete. */
    public function testTableHeaderIsRepeated(): void
    {
        $html = '<table><thead><tr><th>HeaderCell</th><th>B</th></tr></thead><tbody>'
            . str_repeat('<tr><td>FirstLine<br>LastLine</td><td>x</td></tr>', 90) . '</tbody></table>';
        PdfCreator::create($this->template(null))->addFlowingContent($html)->save($this->path);

        $pages = $this->pages();
        self::assertGreaterThan(2, count($pages));
        foreach ($pages as $page) {
            self::assertSame(1, substr_count($page, 'HeaderCell'));
            self::assertSame(substr_count($page, 'FirstLine'), substr_count($page, 'LastLine'));
        }
        self::assertSame(90, substr_count(implode('', $pages), 'LastLine'));
    }

    /** A paragraph and a table row that are higher than a page are split between two words. */
    public function testContentHigherThanPageIsSplit(): void
    {
        $template = $this->template(null);
        $text = str_repeat('Marker <b>bold</b> ', 1500);
        foreach (['<p>' . $text . '</p>', '<table><tr><td>Left</td><td>' . $text . '</td></tr></table>'] as $html) {
            PdfCreator::create($template)->addFlowingContent($html)->save($this->path);

            $pages = $this->pages();
            self::assertGreaterThan(1, count($pages));
            self::assertSame(1500, substr_count(implode('', $pages), 'Marker'));
        }
    }

    /** Fixed and flowing blocks can be combined; the page numbers count all pages. */
    public function testPageNumbersAndTitle(): void
    {
        $creator = PdfCreator::create($this->template(null))
            ->setTitle('Agreement')
            ->setPageNumbers(true)
            ->addContent('<p>Fixed</p>')
            ->addFlowingContent(str_repeat('<p>Text</p>', 60));
        i18n::with_locale('en_US', fn() => $creator->save($this->path));

        $pages = $this->pages();
        self::assertCount(3, $pages);
        foreach ($pages as $index => $page) {
            self::assertStringContainsString('Page ' . ($index + 1) . ' of 3', $page);
            self::assertStringContainsString('Agreement', $page);
        }
    }

    /** The cover comes first, has no page number and takes no content. */
    public function testCoverComesFirst(): void
    {
        $template = $this->template(null);
        $template->Pages()->add(PdfTemplatePage::create(['PageType' => PdfPageType::COVER]));
        $creator = PdfCreator::create($template)->setPageNumbers(true)->addFlowingContent('<p>Text</p>');
        i18n::with_locale('en_US', fn() => $creator->save($this->path));

        [$cover, $page] = $this->pages();
        self::assertStringNotContainsString('(Text)', $cover);
        self::assertStringNotContainsString('Page 1', $cover);
        self::assertStringContainsString('(Text)', $page);
        self::assertStringContainsString('Page 2 of 2', $page);
    }

    /** Inter is embedded, so the text looks the same everywhere. */
    public function testInterIsEmbedded(): void
    {
        $html = '<p>Grüße <b>€</b></p>';
        PdfCreator::create($this->template(null))->setFontFamily('Inter')->addFlowingContent($html)->save($this->path);
        $pdf = (string) file_get_contents($this->path);

        self::assertStringContainsString('/FontFile2', $pdf);
        self::assertStringContainsString('+Inter-Bold', $pdf);
    }

    /** Fonts that are not part of the module are refused before a PDF is created. */
    public function testUnknownFontIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);
        PdfCreator::create($this->template(null))->setFontFamily('unknown');
    }

    /** The key is generated from the name before the validation asks for it. */
    public function testMissingKeyIsGeneratedFromName(): void
    {
        foreach (['MY_INVOICE_TEMPLATE', 'MY_INVOICE_TEMPLATE_2'] as $expected) {
            $template = PdfTemplate::create(['Name' => 'My Invoice Template']);
            $template->write();

            self::assertSame($expected, $template->Ukey);
        }
    }

    private function template(?File $background): PdfTemplate
    {
        $template = PdfTemplate::create(['Name' => 'Test', 'Ukey' => 'PDF-CREATOR-TEST']);
        $template->write();
        foreach ($template->Pages() as $page) {
            $page->BackgroundPdfID = (int) $background?->ID;
            $page->write();
        }

        return $template;
    }

    private function pdfFile(string $text): File
    {
        $pdf = new PdfTemplateDocument();
        $pdf->AddPage();
        $pdf->Cell(0, 10, $text);
        $file = File::create();
        $file->setFromString($pdf->Output('', 'S'), 'background.pdf');
        $file->write();

        return $file;
    }

    /**
     * Returns the uncompressed content of every page in order, spaces included.
     *
     * @return list<string>
     */
    private function pages(): array
    {
        $pdf = (string) file_get_contents($this->path);
        preg_match_all('~/Type\s*/Page\b(?!s).*?/Contents\s*\[?\s*(\d+) 0 R~s', $pdf, $matches);

        return array_map(function (string $id) use ($pdf): string {
            preg_match('/(?:^|\n)' . $id . ' 0 obj\b.*?endstream/s', $pdf, $object);

            return $this->uncompressed($object[0] ?? '');
        }, $matches[1]);
    }

    /**
     * Returns the document with all streams uncompressed; TCPDF 7 ignores setCompression(false).
     */
    private function uncompressed(string $pdf): string
    {
        return (string) preg_replace_callback(
            '/stream\r?\n(.*?)\r?\nendstream/s',
            static fn(array $match): string => (string) (@gzuncompress($match[1]) ?: $match[1]),
            $pdf
        );
    }
}
