<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Helpers;

use Psr\Log\LoggerInterface;
use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injector;
use TCPDF;

/**
 * TCPDF document that can place the first page of an existing PDF behind the content.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Helpers
 */
class PdfTemplateDocument extends TCPDF
{
    use BundledPdfFonts;

    /** Font families that ship with this module. */
    public const FONT_FAMILIES = ['helvetica', 'times', 'courier', 'dejavusans', 'inter'];

    /**
     * Prints nothing: TCPDF 7 ignores setPrintHeader(false) on pages created by a break inside writeHTML().
     */
    public function Header(): void
    {
    }

    /**
     * Prints nothing: TCPDF 7 ignores setPrintFooter(false) on pages created by a break inside writeHTML().
     */
    public function Footer(): void
    {
    }

    /**
     * Reduces rules to a plain line before rendering HTML.
     *
     * TCPDF 7 silently drops the text after a page break when an <hr> has a size or a border.
     */
    public function writeHTMLCell(
        $w,
        $h,
        $x,
        $y,
        $html = '',
        $border = 0,
        $ln = 0,
        $fill = false,
        $reseth = true,
        $align = '',
        $autopadding = true
    ): void {
        $html = preg_replace('/<hr\b[^>]*>/i', '<hr />', (string) $html) ?? (string) $html;

        parent::writeHTMLCell($w, $h, $x, $y, $html, $border, $ln, $fill, $reseth, $align, $autopadding);
    }

    /**
     * Places the first page of the given PDF file as background of the current page.
     *
     * The page is imported as vector content, so text stays sharp and no Imagick is needed.
     * A file that cannot be imported is logged and skipped: the document itself stays usable.
     *
     * @param File|null $file
     * @param float     $width  Target width in mm
     * @param float     $height Target height in mm
     * @return void
     */
    public function placeBackground(?File $file, float $width, float $height): void
    {
        $content = $file?->exists() ? (string) $file->getString() : '';
        if ($content === '') {
            return;
        }

        try {
            $engine = $this->engine();
            $template = $engine->importPage($engine->setImportSourceData($content), 1);
            $engine->useImportedPage($template, 0, 0, $width, $height, ['keepAspectRatio' => false]);
        } catch (\Exception $exception) {
            Injector::inst()->get(LoggerInterface::class)->warning(
                'The background PDF could not be imported.',
                ['fileID' => $file->ID, 'exception' => $exception]
            );
        }
    }
}
