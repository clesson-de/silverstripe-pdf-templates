<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Tests\Services;

use Clesson\Silverstripe\Forms\GridField\GridFieldRecordDates;
use Clesson\Silverstripe\PdfTemplates\Constants\PdfPageType;
use Clesson\Silverstripe\PdfTemplates\Forms\GridFieldConfig_PdfTemplatePagesInPdfTemplate;
use Clesson\Silverstripe\PdfTemplates\Forms\GridFieldConfig_PdfTemplatesInSiteConfig;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfTemplateDocument;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplate;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplatePage;
use Clesson\Silverstripe\PdfTemplates\Services\PdfBackgroundImage;
use Clesson\Silverstripe\PdfTemplates\Services\PdfTemplatePreview;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SimpleXMLElement;

/**
 * Checks the preview of a template in the overview.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Tests
 */
class PdfTemplatePreviewTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('PdfTemplatePreviewTest');
        Injector::inst()->registerService(new NullLogger(), LoggerInterface::class);
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    /** LEFT and RIGHT touch each other like an open book. */
    public function testLeftAndRightAreADoublePage(): void
    {
        $preview = $this->preview($this->template());

        self::assertSame(['0', '210'], $this->positions($preview));
        self::assertSame('0 0 420 297', (string) $preview['viewBox']);
    }

    /** The cover stands alone in front of the double page and has no placeholders, nothing is printed on it. */
    public function testCoverIsASinglePage(): void
    {
        $template = $this->template();
        PdfTemplatePage::create(['PageType' => PdfPageType::COVER, 'PdfTemplateID' => $template->ID, 'Sort' => 9])->write();
        $preview = $this->preview($template);

        self::assertSame(['0', '235.2', '445.2'], $this->positions($preview));
        self::assertCount(0, $preview->svg[0]->g);
        self::assertCount(1, $preview->svg[0]->path);
        self::assertCount(1, $preview->svg[1]->g);
    }

    /** The PDF uses LEFT for all pages then, so does the preview. */
    public function testMissingRightPageIsReplacedByLeft(): void
    {
        $template = $this->template();
        $template->Pages()->find('PageType', PdfPageType::RIGHT)->delete();
        $preview = $this->preview($template);

        self::assertSame(['0', '210'], $this->positions($preview));
        self::assertSame((string) $preview->svg[0]->path['d'], (string) $preview->svg[1]->path['d']);
    }

    /** Placeholders stay within the margins and use the font colour. */
    public function testPlaceholdersFillTheContentArea(): void
    {
        $template = $this->template();
        $left = $template->Pages()->find('PageType', PdfPageType::LEFT);
        $left->update(['MarginTop' => 60, 'MarginRight' => 20, 'MarginBottom' => 35, 'MarginLeft' => 25, 'FontColorR' => 255])->write();
        $page = $this->preview($template)->svg[0];

        self::assertSame('M0 60H210M0 262H210M25 0V297M190 0V297', (string) $page->path['d']);
        self::assertSame('#ff0000', (string) $page->g['fill']);
        $bottom = 0.0;
        foreach ($page->g->rect as $bar) {
            self::assertSame(25.0, (float) $bar['x']);
            self::assertGreaterThanOrEqual(60.0, (float) $bar['y']);
            self::assertLessThanOrEqual(165.0, (float) $bar['width']);
            $bottom = (float) $bar['y'] + (float) $bar['height'];
            self::assertLessThanOrEqual(262.0, $bottom);
        }
        self::assertGreaterThan(210.0, $bottom);
    }

    /** Margins that leave no room are shown, but nothing is drawn outside of the page. */
    public function testPageWithoutContentAreaHasNoPlaceholders(): void
    {
        $template = $this->template();
        $template->Pages()->find('PageType', PdfPageType::LEFT)->update(['MarginLeft' => 200, 'MarginRight' => 50])->write();

        self::assertCount(0, $this->preview($template)->svg[0]->g->rect);
    }

    /** Wide formats are limited in width, so that the table keeps its shape. */
    public function testLandscapeKeepsWithinTheLimits(): void
    {
        $template = $this->template();
        $template->update(['PageSizeWidth' => 420, 'PageSizeHeight' => 297])->write();
        $preview = $this->preview($template);

        self::assertSame(['290', '103'], [(string) $preview['width'], (string) $preview['height']]);
    }

    /** Every page shows its own background. */
    public function testBackgroundIsShownBehindTheContent(): void
    {
        $template = $this->template();
        $left = $template->Pages()->find('PageType', PdfPageType::LEFT);
        $left->BackgroundPdfID = $this->pdfFile()->ID;
        $left->write();
        Injector::inst()->registerService(new class extends PdfBackgroundImage {
            /** @inheritdoc */
            public function getDataUri(?File $file): string
            {
                return $file?->exists() ? 'data:image/png;base64,AAAA' : '';
            }
        }, PdfBackgroundImage::class);
        $preview = $this->preview($template);

        self::assertSame('data:image/png;base64,AAAA', (string) $preview->svg[0]->image['href']);
        self::assertCount(0, $preview->svg[1]->image);
    }

    /** Works on servers with and without Imagick. */
    public function testBackgroundImageDependsOnTheServer(): void
    {
        $images = PdfBackgroundImage::singleton();
        $image = $images->getDataUri($this->pdfFile());

        $images->isSupported() ? self::assertStringStartsWith('data:image/png;base64,', $image) : self::assertSame('', $image);
        self::assertSame('', $images->getDataUri(null));
    }

    /** An unreadable file must not break the overview. */
    public function testBrokenBackgroundHasNoImage(): void
    {
        $file = File::create();
        $file->setFromString('not a pdf', 'broken.pdf');
        $file->write();

        self::assertSame('', PdfBackgroundImage::singleton()->getDataUri($file));
    }

    /** The preview is the first column and reaches the table as HTML. */
    public function testPreviewIsTheFirstColumn(): void
    {
        $template = $this->template();
        $config = GridFieldConfig_PdfTemplatesInSiteConfig::create();
        $columns = $config->getComponentByType(GridFieldDataColumns::class);
        $grid = GridField::create('PdfTemplates', 'PdfTemplates', PdfTemplate::get(), $config);

        self::assertSame('Preview', array_key_first($columns->getDisplayFields($grid)));
        $template->Name = '<b>Invoice</b>';
        $content = $columns->getColumnContent($grid, $template, 'Preview');
        self::assertStringStartsWith('<svg ', $content);
        self::assertStringContainsString('<span class="d-md-none">&lt;b&gt;Invoice&lt;/b&gt;</span>', $content);
    }

    /** One column shows when a record was created and changed, in both lists. */
    public function testDatesShareOneColumn(): void
    {
        foreach ([GridFieldConfig_PdfTemplatesInSiteConfig::create(), GridFieldConfig_PdfTemplatePagesInPdfTemplate::create()] as $config) {
            $columns = GridField::create('Records', 'Records', PdfTemplate::get(), $config)->getColumns();

            self::assertContains(GridFieldRecordDates::COLUMN, $columns);
            self::assertSame([], array_intersect(['Created', 'LastEdited'], $columns));
        }
    }

    private function template(): PdfTemplate
    {
        $template = PdfTemplate::create(['Name' => 'Test', 'Ukey' => 'PDF-PREVIEW-TEST']);
        $template->write();

        return $template;
    }

    private function preview(PdfTemplate $template): SimpleXMLElement
    {
        $svg = PdfTemplatePreview::singleton()->render(PdfTemplate::get()->byID($template->ID));

        return new SimpleXMLElement(str_replace(' xmlns="http://www.w3.org/2000/svg"', '', $svg));
    }

    /**
     * Returns the left edges of the pages.
     *
     * @return list<string>
     */
    private function positions(SimpleXMLElement $preview): array
    {
        $positions = [];
        foreach ($preview->svg as $page) {
            $positions[] = (string) $page['x'];
        }

        return $positions;
    }

    private function pdfFile(): File
    {
        $pdf = new PdfTemplateDocument();
        $pdf->AddPage();
        $file = File::create();
        $file->setFromString($pdf->Output('', 'S'), 'background.pdf');
        $file->write();

        return $file;
    }
}
