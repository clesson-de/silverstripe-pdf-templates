<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Services;

use Clesson\Silverstripe\PdfTemplates\Constants\PdfPageType;
use Clesson\Silverstripe\PdfTemplates\Helpers\PdfPlaceholderLayout;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplate;
use Clesson\Silverstripe\PdfTemplates\Models\PdfTemplatePage;
use SilverStripe\Core\Injector\Injectable;

/**
 * Draws a small preview of a template: the cover as a single page, LEFT and RIGHT as a double page.
 *
 * Every page shows its background, the margins as dashed lines and placeholders in the content area. The
 * preview is an inline SVG drawn from the current values, so it is never outdated.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Services
 */
class PdfTemplatePreview
{
    use Injectable;

    /** Largest height of the preview in pixels. */
    private const MAX_HEIGHT = 130;

    /** Largest width of the preview in pixels. */
    private const MAX_WIDTH = 290;

    /** Distance between cover and double page as part of the page width. */
    private const GAP = 0.12;

    /** Width in mm for which the sizes of the placeholders are made. */
    private const REFERENCE_WIDTH = 210.0;

    /** Keeps lines one pixel wide at every size of the preview. */
    private const THIN = 'fill="none" stroke-width="1" vector-effect="non-scaling-stroke"';

    /**
     * Returns the preview as inline SVG, or an empty string if the template has no pages.
     *
     * @param PdfTemplate $template
     * @return string
     */
    public function render(PdfTemplate $template): string
    {
        [$width, $height] = $this->pageSize($template);
        $svg = '';
        $x = 0.0;
        foreach ($this->sheets($template) as $sheet) {
            $x += $x > 0 ? $width * self::GAP : 0;
            foreach ($sheet as $position => $page) {
                $svg .= sprintf('<svg x="%s" width="%s" height="%s">%s</svg>', $x, $width, $height, $this->page($page, $width, $height, $position));
                $x += $width;
            }
        }

        return $svg === '' ? '' : $this->frame($svg, $x, $height);
    }

    /**
     * Returns the sheets side by side: the cover alone, then the double page.
     *
     * A missing side is replaced by the other one, as {@see PdfCreator} does.
     *
     * @param PdfTemplate $template
     * @return list<list<PdfTemplatePage>>
     */
    private function sheets(PdfTemplate $template): array
    {
        $pages = [];
        foreach ($template->Pages()->sort('Sort ASC') as $page) {
            $pages[$page->PageType] ??= $page;
        }
        $left = $pages[PdfPageType::LEFT] ?? $pages[PdfPageType::RIGHT] ?? null;
        $right = $pages[PdfPageType::RIGHT] ?? $left;

        return array_values(array_filter([
            array_filter([$pages[PdfPageType::COVER] ?? null]),
            array_filter([$left, $right]),
        ]));
    }

    /**
     * Returns width and height of a page in mm, A4 if the template has no size.
     *
     * @param PdfTemplate $template
     * @return array{float, float}
     */
    private function pageSize(PdfTemplate $template): array
    {
        $size = $template->dbObject('PageSize');

        return $size?->exists() ? [(float) $size->getWidth(), (float) $size->getHeight()] : [210.0, 297.0];
    }

    /**
     * Wraps the pages and limits the size on screen.
     *
     * @param string $pages
     * @param float  $width
     * @param float  $height
     * @return string
     */
    private function frame(string $pages, float $width, float $height): string
    {
        $scale = min(self::MAX_HEIGHT / $height, self::MAX_WIDTH / $width);

        return sprintf(
            '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="%s" width="%d" height="%d" viewBox="0 0 %s %s" style="display:block">%s</svg>',
            htmlspecialchars(_t(PdfTemplate::class . '.PREVIEW', 'Preview')),
            (int) round($width * $scale),
            (int) round($height * $scale),
            $width,
            $height,
            $pages
        );
    }

    /**
     * Draws one page: paper, background, placeholders, margins and the edge of the paper.
     *
     * @param PdfTemplatePage $page
     * @param float           $width
     * @param float           $height
     * @param int             $position 0 for the left, 1 for the right page
     * @return string
     */
    private function page(PdfTemplatePage $page, float $width, float $height, int $position): string
    {
        return '<rect width="100%" height="100%" fill="#fff"/>'
            . $this->background($page)
            . $this->placeholders($page, $width, $height, $position)
            . $this->margins($page, $width, $height)
            . '<rect width="100%" height="100%" stroke="#adb5bd" ' . self::THIN . '/>';
    }

    /**
     * Returns the background, stretched to the page as in the PDF.
     *
     * @param PdfTemplatePage $page
     * @return string
     */
    private function background(PdfTemplatePage $page): string
    {
        $image = PdfBackgroundImage::singleton()->getDataUri($page->BackgroundPdf());

        return $image === '' ? '' : '<image width="100%" height="100%" preserveAspectRatio="none" href="' . $image . '"/>';
    }

    /**
     * Returns the placeholders in the font colour of the page. A cover has none, nothing is printed on it.
     *
     * @param PdfTemplatePage $page
     * @param float           $width
     * @param float           $height
     * @param int             $position
     * @return string
     */
    private function placeholders(PdfTemplatePage $page, float $width, float $height, int $position): string
    {
        if ($page->PageType === PdfPageType::COVER) {
            return '';
        }

        $left = (float) $page->MarginLeft;
        $top = (float) $page->MarginTop;
        $scale = min($width, $height) / self::REFERENCE_WIDTH;
        $bars = PdfPlaceholderLayout::rectangles($left, $top, $width - $left - (float) $page->MarginRight, $height - $top - (float) $page->MarginBottom, $scale, $position);

        return '<g fill="' . ($page->dbObject('FontColor')?->getCssHex() ?: '#000000') . '" fill-opacity="0.2">' . implode('', array_map(
            static fn(array $bar): string => vsprintf('<rect x="%s" y="%s" width="%s" height="%s" rx="1"/>', array_map(static fn(float $value): float => round($value, 2), $bar)),
            $bars
        )) . '</g>';
    }

    /**
     * Returns the margins as dashed lines across the page.
     *
     * @param PdfTemplatePage $page
     * @param float           $width
     * @param float           $height
     * @return string
     */
    private function margins(PdfTemplatePage $page, float $width, float $height): string
    {
        $path = sprintf(
            'M0 %sH%sM0 %sH%sM%s 0V%sM%s 0V%s',
            (float) $page->MarginTop,
            $width,
            $height - (float) $page->MarginBottom,
            $width,
            (float) $page->MarginLeft,
            $height,
            $width - (float) $page->MarginRight,
            $height
        );

        return '<path d="' . $path . '" stroke="#e74c3c" stroke-dasharray="3 2" ' . self::THIN . '/>';
    }
}
