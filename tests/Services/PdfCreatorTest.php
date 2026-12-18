<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Tests\Services;

use Clesson\Silverstripe\PdfTemplates\Helpers\PdfTemplateDocument;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplate;
use Clesson\Silverstripe\PdfTemplates\Services\PdfCreator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;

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
        foreach (['helvetica', 'times', 'courier', 'dejavusans'] as $family) {
            $html .= '<p style="font-family: ' . $family . '">a <b>b</b> <i>i</i> <b><i>bi</i></b></p>';
        }
        PdfCreator::create($this->template(null))->addContent($html)->save($this->path);
        $pdf = (string) file_get_contents($this->path);

        foreach (['Helvetica-BoldOblique', 'Times-BoldItalic', 'Courier-BoldOblique', 'DejaVuSans-BoldOblique'] as $font) {
            self::assertStringContainsString($font, $pdf);
        }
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
