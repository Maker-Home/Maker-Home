<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\Listings;

use App\Support\Api\ShownRefusal;

/**
 * What the session's form's "Post to" draws (docs/design.md EVT-38): for a person who may not read the
 * places, a line that says so; for a repeat, the line that leads to the first session of its run; where the
 * places could not be read, the refusal; where none is set up, a line that says so; and otherwise a tick
 * for each place, for each type of session the form may be sent as.
 */
final readonly class ListingFieldset
{
    /**
     * @param  bool  $seen  Whether the person may read the places (`listSessionPublishers`).
     * @param  list<ListingTick>  $places  The places, by name as the server gave them.
     * @param  list<string>  $types  The types of session ticks are drawn for, each a key of {@see ListingTick::$posted}.
     * @param  ?string  $firstOfRunId  For a repeat, the first session of its run, which its listings are; null otherwise.
     * @param  ?ShownRefusal  $refusal  The refusal of the places, where they could not be read.
     */
    public function __construct(
        public bool $seen,
        public array $places = [],
        public array $types = [],
        public ?string $firstOfRunId = null,
        public ?ShownRefusal $refusal = null,
    ) {}
}
