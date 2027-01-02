<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Services;

use Imagick;
use Psr\Log\LoggerInterface;
use Psr\SimpleCache\CacheInterface;
use SilverStripe\Assets\File;
use SilverStripe\Core\Injector\Injectable;
use SilverStripe\Core\Injector\Injector;
use Throwable;

/**
 * Turns the first page of a background PDF into a small image for the previews in the CMS.
 *
 * The image is a data URI and only kept in the cache: letterheads contain company data and must not
 * appear as public files. Needs the PHP extension Imagick with Ghostscript; without them there is no image.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Services
 */
class PdfBackgroundImage
{
    use Injectable;

    /** Name of the cache service, see _config/config.yml. */
    private const CACHE = CacheInterface::class . '.PdfTemplatesPreview';

    /** Longest side of the image in pixels, enough for a sharp preview on high-resolution screens. */
    private const MAX_SIZE = 400;

    /** Resolution used to read the PDF, higher than needed so that small texts are smoothed. */
    private const RESOLUTION = 100;

    /** Seconds until a PDF that could not be read is tried again. */
    private const RETRY_AFTER = 3600;

    /**
     * Returns the first page as data URI, or an empty string if there is no image.
     *
     * @param File|null $file
     * @return string
     */
    public function getDataUri(?File $file): string
    {
        if (!$file?->exists() || !$this->isSupported()) {
            return '';
        }

        $cache = Injector::inst()->get(self::CACHE);
        $key = 'background-' . sha1((string) $file->getHash());
        $image = $cache->get($key);
        if ($image === null) {
            $image = $this->render($file);
            $cache->set($key, $image, $image === '' ? self::RETRY_AFTER : null);
        }

        return $image;
    }

    /**
     * Returns whether this server can turn a PDF into an image.
     *
     * @return bool
     */
    public function isSupported(): bool
    {
        return extension_loaded('imagick') && Imagick::queryFormats('PDF') !== [];
    }

    /**
     * Renders the image; a file that cannot be read is logged and skipped.
     *
     * @param File $file
     * @return string
     */
    private function render(File $file): string
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'pdf_background_');
        try {
            file_put_contents($path, (string) $file->getString());

            return 'data:image/png;base64,' . base64_encode($this->readFirstPage($path));
        } catch (Throwable $exception) {
            Injector::inst()->get(LoggerInterface::class)->warning(
                'No preview image could be created from the background PDF.',
                ['fileID' => $file->ID, 'exception' => $exception]
            );

            return '';
        } finally {
            @unlink($path);
        }
    }

    /**
     * Returns the first page as PNG on a white background.
     *
     * @param string $path
     * @return string
     */
    private function readFirstPage(string $path): string
    {
        $pdf = new Imagick();
        $pdf->setResolution(self::RESOLUTION, self::RESOLUTION);
        $pdf->readImage('pdf:' . $path . '[0]');
        $pdf->setImageBackgroundColor('white');
        $image = $pdf->mergeImageLayers(Imagick::LAYERMETHOD_FLATTEN);
        $image->transformImageColorspace(Imagick::COLORSPACE_SRGB);
        $image->thumbnailImage(self::MAX_SIZE, self::MAX_SIZE, true);
        $image->setImageFormat('png');

        return $image->getImageBlob();
    }
}
