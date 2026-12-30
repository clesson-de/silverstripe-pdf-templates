<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Tests\Helpers;

use Clesson\Silverstripe\PdfTemplates\Helpers\HtmlSplitter;
use PHPUnit\Framework\TestCase;

/**
 * Splits inline HTML without losing words or tags.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Tests
 */
class HtmlSplitterTest extends TestCase
{
    /** Open tags continue in the second part. */
    public function testTagsAreClosedAndOpenedAgain(): void
    {
        $fits = static fn(string $html): bool => strlen(strip_tags($html)) <= 8;

        self::assertSame(
            ['a <b class="x">bb cc </b>', '<b class="x">dd</b> ee'],
            HtmlSplitter::split('a <b class="x">bb cc dd</b> ee', $fits)
        );
    }

    /** The second part does not start with an empty tag or a blank line. */
    public function testClosingTagsStayInTheFirstPart(): void
    {
        $fits = static fn(string $html): bool => strlen(strip_tags($html)) <= 2;

        self::assertSame(['<b>aa</b><br> ', 'bb'], HtmlSplitter::split('<b>aa</b><br> bb', $fits));
    }

    /** At least one word is taken, otherwise the caller would never finish. */
    public function testFirstWordIsAlwaysTaken(): void
    {
        self::assertSame(['one ', 'two'], HtmlSplitter::split('one two', static fn(): bool => false));
        self::assertSame(['one', ''], HtmlSplitter::split('one', static fn(): bool => false));
    }

    /** Content that fits stays as it is. */
    public function testFittingContentIsNotTouched(): void
    {
        self::assertSame(['<i>a</i> b', ''], HtmlSplitter::split('<i>a</i> b', static fn(): bool => true));
    }
}
