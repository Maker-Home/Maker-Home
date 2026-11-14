<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * One page of the trail, newest first, where the next page starts, and the people whose kept-apart values
 * the page shows, whose reading the caller may have to record (docs/design.md AUD-2).
 */
final readonly class AuditPage
{
    /**
     * @param  list<AuditEntryView>  $entries  The entries, newest first.
     * @param  ?int  $nextBefore  The position to read before for the next page; null on the last page.
     * @param  list<string>  $shownFor  The public ids, as the trail names them, of the people whose kept-apart values the page shows.
     */
    public function __construct(
        public array $entries,
        public ?int $nextBefore,
        public array $shownFor = [],
    ) {}
}
