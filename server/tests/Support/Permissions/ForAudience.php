<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\AudienceRecord;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A record for a set of people, as a page is.
 */
final readonly class ForAudience implements AudienceRecord
{
    /**
     * @param  PeopleSetChoice  $audience  The set it is for.
     */
    public function __construct(private PeopleSetChoice $audience) {}

    /**
     * The set it is for.
     */
    #[\Override]
    public function audience(): PeopleSetChoice
    {
        return $this->audience;
    }
}
