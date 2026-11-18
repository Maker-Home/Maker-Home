<?php

declare(strict_types=1);

namespace App\Support\Notifications;

/**
 * One page of the recipients of a hook's notification (docs/design.md NTF-1): the people whose row keys
 * are after one key and up to another, in the order of their row keys. The pages of one hand-out follow
 * each other with no gap and no overlap, so every recipient is on one page, and a page names no person,
 * so a queued page carries no one's details.
 */
final readonly class NotificationPage
{
    /**
     * @param  int  $afterKey  The row key the page starts after; 0 for the first.
     * @param  int  $throughKey  The last row key it takes.
     */
    public function __construct(
        public int $afterKey,
        public int $throughKey,
    ) {}

    /**
     * The pages of some row keys in order, each of at most a number of them.
     *
     * @param  list<int>  $keys  The row keys, in ascending order.
     * @param  positive-int  $size  The most keys a page takes.
     * @return list<self>
     */
    public static function of(array $keys, int $size): array
    {
        $pages = [];
        $after = 0;
        foreach (array_chunk($keys, $size) as $chunk) {
            $through = $chunk[count($chunk) - 1];
            $pages[] = new self($after, $through);
            $after = $through;
        }

        return $pages;
    }
}
