<?php

declare(strict_types=1);

namespace App\Http\Resources\Search;

use App\Support\Contract\Example;
use App\Support\Search\SearchResult as Line;

/**
 * One line of a search (ADM-13): a record the caller may read through the operation that
 * owns it, drawn from the record as that operation would give it to the caller. A record the caller may
 * not be given makes no line.
 */
#[Example(['id' => 'Kq7m8sHd', 'past' => false])]
final readonly class SearchResult
{
    /**
     * @param  string  $id  The record's id, as its own operation takes it.
     * @param  MarkedText  $title  What names the record.
     * @param  ?MarkedText  $detail  A short detail beside it; null where there is none.
     * @param  bool  $past  Whether the record is past: canceled, over, retired, voided, refunded, revoked or off. A client draws it greyed.
     */
    public function __construct(
        public string $id,
        public MarkedText $title,
        public ?MarkedText $detail,
        public bool $past,
    ) {}

    /**
     * The answer for one line.
     *
     * @param  Line  $line  The line.
     */
    public static function of(Line $line): self
    {
        return new self($line->id, MarkedText::of($line->title), $line->detail === null ? null : MarkedText::of($line->detail), $line->past);
    }
}
