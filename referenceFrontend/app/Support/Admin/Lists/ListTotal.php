<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

/**
 * The words a list's pager says of its total (docs/design.md ADM-1, <x-admin.pager>): "142 total", "1
 * total", "1,204 total", and the number and a plus where the count stopped at its ceiling, "10,000+
 * total". The number is the one the server counted for the page drawn; nothing here works one out.
 */
final class ListTotal
{
    /**
     * The words, or null where nothing is said: the list is empty, whose own empty state says so, or the
     * answer carries no total.
     *
     * @param  int  $shown  How many records the page drawn holds.
     * @param  ?int  $totalSize  The answer's `totalSize`; null where it carries none.
     * @param  ?bool  $totalSizeIsMore  The answer's `totalSizeIsMore`: the count stopped at its ceiling.
     */
    public static function words(int $shown, ?int $totalSize, ?bool $totalSizeIsMore): ?string
    {
        if ($shown === 0 || $totalSize === null) {
            return null;
        }

        return number_format($totalSize).($totalSizeIsMore === true ? '+' : '').' total';
    }
}
