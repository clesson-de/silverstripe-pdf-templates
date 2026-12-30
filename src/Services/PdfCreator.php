<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Services;

use Clesson\Silverstripe\PdfTemplates\Constants\PdfPageType;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfFlowParser;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfTemplateDocument;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplate;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplatePage;
use Clesson\Silverstripe\PdfTemplates\ORM\DBRgba;
use TCPDF;

/**
 * Generates PDF documents from a PdfTemplate using TCPDF.
 *
 * Usage:
 * ```php
 * $creator = PdfCreator::create('MY_TEMPLATE');
 * $creator->addContent('<h1>Page one</h1><p>Content here.</p>');
 * $creator->addContent('<p>Page two content.</p>');
 * $creator->save('/path/to/output.pdf');
 * ```
 *
 * Content blocks are added via addContent() (one page each) or addFlowingContent() (as many pages
 * as needed) and accept plain text or HTML.
 * TCPDF renders HTML via writeHTML() — basic tags (h1–h6, p, b, i, ul, table)
 * are supported natively.
 *
 * Page order: COVER (if present, no content consumed) → LEFT → RIGHT → LEFT → RIGHT → …
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Services
 */
class PdfCreator
{
    /** Font size in pt if the page has none. */
    public const DEFAULT_FONT_SIZE = 10;

    /** Font size in pt of the page numbers. */
    private const PAGE_NUMBER_SIZE = 7;

    /**
     * The resolved template model.
     */
    protected PdfTemplate $template;

    /**
     * Content blocks added via addContent().
     *
     * @var string[]
     */
    protected array $contentBlocks = [];

    /**
     * Whether to show margin overlay for debugging.
     */
    protected bool $showMargins = false;

    /**
     * Indexes of the content blocks that may continue on further pages.
     *
     * @var array<int, true>
     */
    private array $flowingBlocks = [];

    /**
     * Font of the content.
     */
    private string $fontFamily = 'helvetica';

    /**
     * Whether every page except the cover gets a page number.
     */
    private bool $showPageNumbers = false;

    /**
     * Title of the document, empty for the name of the template.
     */
    private string $documentTitle = '';

    /**
     * Template pages of the inner pages by page number.
     *
     * @var array<int, PdfTemplatePage>
     */
    private array $innerPages = [];

    /**
     * @param PdfTemplate|string $template PdfTemplate instance or Ukey string.
     * @throws \InvalidArgumentException when the template cannot be found.
     */
    public function __construct(PdfTemplate|string $template)
    {
        if (is_string($template)) {
            /** @var PdfTemplate|null $found */
            $found = PdfTemplate::get()->find('Ukey', $template);

            if (!$found) {
                throw new \InvalidArgumentException(
                    'PdfTemplate with Ukey "' . $template . '" not found.'
                );
            }

            $this->template = $found;
        } else {
            $this->template = $template;
        }
    }

    /**
     * Static factory method for a fluent API.
     *
     * Always creates a PdfCreator instance. Subclasses with different
     * constructor signatures should define their own factory methods.
     *
     * @param PdfTemplate|string $template
     * @return self
     */
    public static function create(PdfTemplate|string $template): self
    {
        return new self($template);
    }

    /**
     * Adds a content block (plain text or HTML) to the next inner page.
     *
     * Content blocks are distributed one per page in the order LEFT → RIGHT → LEFT → …
     * The COVER page (if present) is rendered separately and does not consume a block.
     *
     * TCPDF supports basic HTML tags: h1–h6, p, b, i, u, ul, ol, li, table, tr, td, br, hr, img.
     *
     * @param string $content Plain text or HTML content for the page.
     * @return static
     */
    public function addContent(string $content): static
    {
        $this->contentBlocks[] = $content;
        return $this;
    }

    /**
     * Adds content of any length. It starts on a new page and continues on as many pages as it needs.
     *
     * Every page gets the background and the margins of its template page. Headings stay with the text
     * below, table rows are not split and the table header is repeated.
     *
     * Block elements: h1–h6, p, ul, ol, table, hr, blockquote, div. Inline HTML is rendered by TCPDF.
     *
     * @param string $content Plain text or HTML.
     * @return static
     */
    public function addFlowingContent(string $content): static
    {
        $this->flowingBlocks[count($this->contentBlocks)] = true;

        return $this->addContent($content);
    }

    /**
     * Sets the font of the content, one of the bundled families (e.g. inter).
     *
     * @param string $family
     * @return static
     * @throws \InvalidArgumentException when the font is not part of this module.
     */
    public function setFontFamily(string $family): static
    {
        $family = strtolower($family);
        if (!in_array($family, PdfTemplateDocument::FONT_FAMILIES, true)) {
            throw new \InvalidArgumentException('The font "' . $family . '" is not bundled with this module.');
        }

        $this->fontFamily = $family;
        return $this;
    }

    /**
     * Sets the title of the document. It is shown by PDF viewers and next to the page numbers.
     *
     * @param string $title
     * @return static
     */
    public function setTitle(string $title): static
    {
        $this->documentTitle = $title;
        return $this;
    }

    /**
     * Shows "Page 1 of 5" below the content area of every page except the cover.
     *
     * The text uses the current locale. It needs a bottom margin of at least 6 mm.
     *
     * @param bool $show
     * @return static
     */
    public function setPageNumbers(bool $show): static
    {
        $this->showPageNumbers = $show;
        return $this;
    }

    /**
     * Enables or disables the margin overlay for debugging.
     *
     * When enabled, a semi-transparent gray rectangle is drawn to visualize
     * the content area after margins are applied.
     *
     * @param bool $show
     * @return static
     */
    public function setShowMargins(bool $show): static
    {
        $this->showMargins = $show;
        return $this;
    }

    /**
     * Renders all pages using TCPDF and saves the PDF to the given file path.
     *
     * @param string $filePath Absolute path to the output file.
     * @return void
     * @throws \RuntimeException when TCPDF is not available or the output directory is not writable.
     */
    public function save(string $filePath): void
    {
        if (!class_exists(TCPDF::class)) {
            throw new \RuntimeException(
                'tecnickcom/tcpdf is required for PDF generation. Run: composer require tecnickcom/tcpdf'
            );
        }

        $dir = dirname($filePath);
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new \RuntimeException('Output directory "' . $dir . '" is not writable.');
        }

        // TCPDF only writes to a fixed list of directories, so the file is written here.
        if (file_put_contents($filePath, $this->renderDocument()) === false) {
            throw new \RuntimeException('The PDF could not be written to "' . $filePath . '".');
        }
    }

    /**
     * Renders the cover and all content blocks.
     *
     * @return string Raw PDF content
     */
    private function renderDocument(): string
    {
        $pdf = $this->createDocument();
        $this->renderCover($pdf);
        foreach ($this->contentBlocks as $index => $content) {
            isset($this->flowingBlocks[$index])
                ? $this->renderFlowingContent($pdf, $content)
                : $this->renderContent($pdf, $content);
        }
        if ($this->showPageNumbers) {
            $this->renderPageNumbers($pdf);
        }

        return $pdf->Output('', 'S');
    }

    /**
     * Creates an empty document with the fonts used by the content.
     *
     * @return PdfTemplateDocument
     */
    private function createDocument(): PdfTemplateDocument
    {
        $this->innerPages = [];
        $pdf = new PdfTemplateDocument('P', 'mm', $this->documentSize(), true, 'UTF-8', false);
        $this->registerFonts($pdf);
        $pdf->SetCreator('Silverstripe PDF Templates');
        $pdf->SetAuthor('');
        $pdf->SetTitle($this->documentTitle !== '' ? $this->documentTitle : $this->template->Name);
        $pdf->SetAutoPageBreak(false);
        $pdf->setPrintHeader(false);
        $pdf->setPrintFooter(false);

        return $pdf;
    }

    /**
     * Returns width and height of the pages in mm, A4 if the template has no size.
     *
     * @return array{float, float}
     */
    private function documentSize(): array
    {
        $size = $this->template->dbObject('PageSize');

        return $size && $size->exists() ? [(float) $size->getWidth(), (float) $size->getHeight()] : [210.0, 297.0];
    }

    /**
     * Adds the cover, if the template has one.
     *
     * @param PdfTemplateDocument $pdf
     * @return void
     */
    private function renderCover(PdfTemplateDocument $pdf): void
    {
        $first = array_values($this->buildPageSequence())[0] ?? null;
        if ($first?->PageType === PdfPageType::COVER) {
            $this->startPage($pdf, $first);
        }
    }

    /**
     * Writes a content block to a page of its own.
     *
     * @param PdfTemplateDocument $pdf
     * @param string              $content
     * @return void
     */
    private function renderContent(PdfTemplateDocument $pdf, string $content): void
    {
        $page = $this->startInnerPage($pdf);
        $left = (float) $page->MarginLeft;
        $top = (float) $page->MarginTop;
        $pdf->SetFont($this->fontFamily, '', (int) $page->FontSize > 0 ? (int) $page->FontSize : self::DEFAULT_FONT_SIZE);
        $pdf->SetXY($left, $top);

        if ($this->isHtml($content)) {
            $pdf->writeHTML($content, true, false, true, false, '');
            return;
        }

        $width = $this->documentSize()[0] - $left - (float) $page->MarginRight;
        $pdf->MultiCell($width, 0, $content, 0, 'L', false, 1, $left, $top);
    }

    /**
     * Writes a content block to as many pages as it needs.
     *
     * @param PdfTemplateDocument $pdf
     * @param string              $content
     * @return void
     */
    private function renderFlowingContent(PdfTemplateDocument $pdf, string $content): void
    {
        [$width, $height] = $this->documentSize();
        $ruler = new PdfTemplateDocument('P', 'mm', [$width, $height], true, 'UTF-8', false);
        $this->registerFonts($ruler);
        $ruler->SetAutoPageBreak(false);
        $ruler->AddPage();

        $newPage = fn(): PdfTemplatePage => $this->startInnerPage($pdf);
        (new PdfFlowRenderer($pdf, $ruler, $this->fontFamily, $height, $newPage))
            ->render((new PdfFlowParser($this->contentWidth()))->parse($content));
    }

    /**
     * Returns the width available on both the left and the right page in mm.
     *
     * @return float
     */
    private function contentWidth(): float
    {
        $width = $this->documentSize()[0];
        $widths = array_map(
            static fn(PdfTemplatePage $page): float => $width - (float) $page->MarginLeft - (float) $page->MarginRight,
            [$this->innerPage(1), $this->innerPage(2)]
        );

        return max(10.0, min($widths));
    }

    /**
     * Adds the next inner page, alternately from the LEFT and the RIGHT template page.
     *
     * @param PdfTemplateDocument $pdf
     * @return PdfTemplatePage
     */
    private function startInnerPage(PdfTemplateDocument $pdf): PdfTemplatePage
    {
        $page = $this->innerPage(count($this->innerPages) + 1);
        $this->startPage($pdf, $page);
        $pdf->SetMargins((float) $page->MarginLeft, (float) $page->MarginTop, (float) $page->MarginRight);
        $this->innerPages[$pdf->getPage()] = $page;

        return $page;
    }

    /**
     * Adds a page with the background and the font colour of the template page.
     *
     * @param PdfTemplateDocument $pdf
     * @param PdfTemplatePage     $page
     * @return void
     */
    private function startPage(PdfTemplateDocument $pdf, PdfTemplatePage $page): void
    {
        [$width, $height] = $this->documentSize();
        $pdf->AddPage('P', [$width, $height]);
        $this->applyBackground($pdf, $page);
        if ($this->showMargins) {
            $this->drawMarginOverlay($pdf, $page, $width, $height);
        }
        $this->applyFontColor($pdf, $page);
    }

    /**
     * Selects the font colour of the template page.
     *
     * @param PdfTemplateDocument $pdf
     * @param PdfTemplatePage     $page
     * @return void
     */
    private function applyFontColor(PdfTemplateDocument $pdf, PdfTemplatePage $page): void
    {
        /** @var DBRgba $color */
        $color = $page->dbObject('FontColor');
        $color && $color->exists()
            ? $pdf->SetTextColor($color->getR(), $color->getG(), $color->getB())
            : $pdf->SetTextColor(0, 0, 0);
    }

    /**
     * Writes the title and the page number below the content area of all inner pages.
     *
     * @param PdfTemplateDocument $pdf
     * @return void
     */
    private function renderPageNumbers(PdfTemplateDocument $pdf): void
    {
        [$width, $height] = $this->documentSize();
        $total = $pdf->getNumPages();
        $pdf->setCellPaddings(0, 0, 0, 0);
        foreach ($this->innerPages as $number => $page) {
            $left = (float) $page->MarginLeft;
            $available = $width - $left - (float) $page->MarginRight;
            $y = $height - (float) $page->MarginBottom + 2;
            $text = _t(self::class . '.PAGE_NUMBER', 'Page {number} of {total}', ['number' => $number, 'total' => $total]);
            $pdf->setPage($number);
            $this->applyFontColor($pdf, $page);
            $pdf->SetFont($this->fontFamily, '', self::PAGE_NUMBER_SIZE);
            $pdf->MultiCell($available * 0.75, 0, $this->documentTitle, 0, 'L', false, 1, $left, $y);
            $pdf->MultiCell($available * 0.25, 0, $text, 0, 'R', false, 1, $left + $available * 0.75, $y);
        }
    }

    /**
     * Registers the fonts used by the content. Every registered font becomes part of the file,
     * so the other bundled fonts are left out.
     *
     * @param PdfTemplateDocument $pdf
     * @return void
     */
    protected function registerFonts(PdfTemplateDocument $pdf): void
    {
        $content = implode(' ', $this->contentBlocks);
        $families = array_filter(
            PdfTemplateDocument::FONT_FAMILIES,
            fn(string $family): bool => $family === $this->fontFamily
                || preg_match('/font-family:[^;"]*\b' . $family . '\b|face=["\']?' . $family . '\b/i', $content) === 1
        );

        $pdf->registerBundledFonts(...$families);
    }

    /**
     * Builds the sequence of pages in rendering order:
     * COVER (optional, once) → LEFT, RIGHT, LEFT, RIGHT, … (one per content block).
     *
     * @return PdfTemplatePage[]
     */
    protected function buildPageSequence(): array
    {
        $allPages = $this->template->Pages()->sort('Sort ASC');

        /** @var PdfTemplatePage|null $cover */
        $cover = null;
        /** @var PdfTemplatePage|null $left */
        $left  = null;
        /** @var PdfTemplatePage|null $right */
        $right = null;

        foreach ($allPages as $page) {
            if ($page->PageType === PdfPageType::COVER && !$cover) {
                $cover = $page;
            } elseif ($page->PageType === PdfPageType::LEFT && !$left) {
                $left = $page;
            } elseif ($page->PageType === PdfPageType::RIGHT && !$right) {
                $right = $page;
            }
        }

        $sequence = [];

        if ($cover) {
            $sequence[] = $cover;
        }

        $count = count($this->contentBlocks);
        for ($i = 0; $i < $count; $i++) {
            $sequence[] = ($i % 2 === 0) ? ($left ?? $right) : ($right ?? $left);
        }

        return array_filter($sequence);
    }

    /**
     * Returns the template page of an inner page: odd pages use LEFT, even pages RIGHT.
     *
     * @param int $number Number of the inner page, starting at 1
     * @return PdfTemplatePage
     */
    private function innerPage(int $number): PdfTemplatePage
    {
        $pages = array_filter(
            $this->buildPageSequence(),
            static fn(PdfTemplatePage $page): bool => $page->PageType !== PdfPageType::COVER
        );
        $page = array_values($pages)[$number - 1] ?? null;
        if ($page) {
            return $page;
        }

        // Flowing content needs more pages than there are blocks
        $left = $this->findPage(PdfPageType::LEFT);
        $right = $this->findPage(PdfPageType::RIGHT);

        return ($number % 2 === 1 ? $left ?? $right : $right ?? $left) ?? PdfTemplatePage::create();
    }

    /**
     * Returns the first template page of a type.
     *
     * @param string $type One of the PdfPageType constants
     * @return PdfTemplatePage|null
     */
    private function findPage(string $type): ?PdfTemplatePage
    {
        return $this->template->Pages()->sort('Sort ASC')->find('PageType', $type);
    }

    /**
     * Applies the background PDF as the first layer of the current TCPDF page.
     *
     * @param PdfTemplateDocument $pdf
     * @param PdfTemplatePage     $page
     * @return void
     */
    protected function applyBackground(PdfTemplateDocument $pdf, PdfTemplatePage $page): void
    {
        [$width, $height] = $this->documentSize();

        $pdf->placeBackground($page->BackgroundPdf(), $width, $height);
    }

    /**
     * Draws a semi-transparent gray rectangle over the content area to visualize margins.
     *
     * @param TCPDF           $pdf
     * @param PdfTemplatePage $page
     * @param float           $pageW
     * @param float           $pageH
     * @return void
     */
    protected function drawMarginOverlay(TCPDF $pdf, PdfTemplatePage $page, float $pageW, float $pageH): void
    {
        $ml = (float) $page->MarginLeft;
        $mt = (float) $page->MarginTop;
        $mr = (float) $page->MarginRight;
        $mb = (float) $page->MarginBottom;

        // Draw red lines at margin boundaries
        $pdf->SetDrawColor(255, 0, 0);
        $pdf->SetLineWidth(0.5);

        // Top margin line (horizontal)
        $pdf->Line(0, $mt, $pageW, $mt);

        // Bottom margin line (horizontal)
        $pdf->Line(0, $pageH - $mb, $pageW, $pageH - $mb);

        // Left margin line (vertical)
        $pdf->Line($ml, 0, $ml, $pageH);

        // Right margin line (vertical)
        $pdf->Line($pageW - $mr, 0, $pageW - $mr, $pageH);

        // Draw semi-transparent gray rectangle in content area
        $contentX = $ml;
        $contentY = $mt;
        $contentW = $pageW - $ml - $mr;
        $contentH = $pageH - $mt - $mb;

        $pdf->SetAlpha(0.2);
        $pdf->SetFillColor(200, 200, 200);
        $pdf->Rect($contentX, $contentY, $contentW, $contentH, 'F');

        // Reset
        $pdf->SetAlpha(1);
        $pdf->SetDrawColor(0, 0, 0);
    }

    /**
     * Returns true when the given string appears to contain HTML markup.
     *
     * @param string $content
     * @return bool
     */
    protected function isHtml(string $content): bool
    {
        return $content !== strip_tags($content);
    }

}
