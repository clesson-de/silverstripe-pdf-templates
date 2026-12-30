<?php

declare(strict_types=1);

namespace Clesson\Silverstripe\PdfTemplates\Helpers;

use Closure;

/**
 * Splits inline HTML between two words. Open tags are closed in the first part and opened again in the second.
 *
 * @package Clesson\Silverstripe\PdfTemplates
 * @subpackage Helpers
 */
class HtmlSplitter
{
    /** Elements without a closing tag. */
    private const VOID = ['br', 'hr', 'img', 'wbr'];

    /**
     * Returns the longest beginning that fits and the rest. The beginning has at least one word.
     *
     * @param string                $html
     * @param Closure(string): bool $fits
     * @return array{string, string}
     */
    public static function split(string $html, Closure $fits): array
    {
        if ($html === '' || $fits($html)) {
            return [$html, ''];
        }

        // Tags, or words with the blanks behind them. A non-breaking space does not separate words.
        preg_match_all('/<(?:"[^"]*"|\'[^\']*\'|[^>"\'])*>|[^< \t\r\n]+[ \t\r\n]*|[ \t\r\n]+|</u', $html, $matches);
        $tokens = $matches[0];
        $words = array_keys(array_filter($tokens, static fn(string $token): bool => !str_starts_with($token, '<') && trim($token) !== ''));
        $low = 0;
        $high = count($words) - 1;
        while ($low < $high) {
            $middle = intdiv($low + $high + 1, 2);
            [$low, $high] = $fits(self::cut($tokens, $words[$middle] + 1)[0]) ? [$middle, $high] : [$low, $middle - 1];
        }

        return $words === [] ? [$html, ''] : self::cut($tokens, $words[$low] + 1);
    }

    /**
     * Cuts the tokens at the given position.
     *
     * @param list<string> $tokens
     * @param int          $position
     * @return array{string, string}
     */
    private static function cut(array $tokens, int $position): array
    {
        // Closing tags and line breaks behind the last word belong to the first part
        while (preg_match('~^(</|<br\b|[ \t\r\n]+$)~i', $tokens[$position] ?? '') === 1) {
            $position++;
        }

        $open = self::openTags(array_slice($tokens, 0, $position));
        $closing = array_map(static fn(string $name): string => '</' . $name . '>', array_reverse(array_column($open, 0)));
        $rest = implode('', array_slice($tokens, $position));

        return [
            implode('', array_slice($tokens, 0, $position)) . implode('', $closing),
            trim(strip_tags($rest, '<img>')) === '' ? '' : implode('', array_column($open, 1)) . $rest,
        ];
    }

    /**
     * Returns name and source of all tags that are still open at the end of the tokens.
     *
     * @param list<string> $tokens
     * @return list<array{string, string}>
     */
    private static function openTags(array $tokens): array
    {
        $open = [];
        foreach ($tokens as $token) {
            if (preg_match('~^<(/?)([a-z][a-z0-9]*)~i', $token, $match) !== 1 || in_array(strtolower($match[2]), self::VOID, true)) {
                continue;
            }
            if ($match[1] === '/') {
                array_pop($open);
            } else {
                $open[] = [$match[2], $token];
            }
        }

        return $open;
    }
}
