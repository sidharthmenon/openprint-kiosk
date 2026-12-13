<?php

declare(strict_types=1);

namespace App\Support;

/**
 * SRS 7.9 page range grammar: comma-separated `N`, `N-M` or `N-` (to the end), 1-based, spaces ignored.
 * Pages past the end are dropped; the result is sorted and de-duplicated. The agent applies the same rules.
 */
final class PageRange
{
    /** @return list<int>|null the selected pages, or null when the syntax is bad or nothing is selected */
    public static function select(?string $range, int $pageCount): ?array
    {
        $range = str_replace(' ', '', (string) $range);

        if ($range === '') {
            return $pageCount > 0 ? range(1, $pageCount) : null;
        }

        $pages = [];

        foreach (explode(',', $range) as $item) {
            if (! preg_match('/^(\d+)(?:-(\d*))?$/', $item, $match)) {
                return null;
            }

            $from = (int) $match[1];
            $to = ! isset($match[2]) ? $from : ($match[2] === '' ? $pageCount : (int) $match[2]);

            if ($from < 1 || $to < $from) {
                return null;
            }

            for ($page = $from; $page <= min($to, $pageCount); $page++) {
                $pages[$page] = true;
            }
        }

        $pages = array_keys($pages);
        sort($pages);

        return $pages === [] ? null : $pages;
    }
}
