<?php

declare(strict_types=1);

namespace App\Support\Search;

/**
 * One line of a search result (docs/design.md ADM-13): the record's public id, a title and a detail drawn
 * from the record as the caller may read it through the operation that owns it, with the places to mark,
 * and whether the record is past (canceled, over, retired, voided, refunded, revoked or off), so it is
 * drawn greyed and last.
 */
final readonly class SearchResult
{
    /**
     * @param  string  $id  The record's public id.
     * @param  MarkedText  $title  What names the record.
     * @param  ?MarkedText  $detail  A short detail beside it; null for none.
     * @param  bool  $past  Whether the record is past.
     */
    public function __construct(
        public string $id,
        public MarkedText $title,
        public ?MarkedText $detail = null,
        public bool $past = false,
    ) {}
}
