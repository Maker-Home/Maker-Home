<?php

declare(strict_types=1);

namespace App\Support\Audit;

/**
 * One page of the trail, newest first, and where the next page starts.
 */
final readonly class AuditPage
{
    /**
     * @param  list<AuditEntryView>  $entries  The entries, newest first.
     * @param  ?int  $nextBefore  The position to read before for the next page; null on the last page.
     */
    public function __construct(
        public array $entries,
        public ?int $nextBefore,
    ) {}
}
