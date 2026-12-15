<?php

declare(strict_types=1);

namespace Tests\Support\Permissions;

use App\Contracts\Permissions\AudienceRecord;
use App\Support\PeopleSets\PeopleSetChoice;

/**
 * A record for a set of people, as a page is, or for every person signed in, as a program for everyone is.
 */
final readonly class ForAudience implements AudienceRecord
{
    /**
     * @param  ?PeopleSetChoice  $audience  The set it is for; null for every person signed in.
     */
    public function __construct(private ?PeopleSetChoice $audience) {}

    /**
     * The set it is for; null for every person signed in.
     */
    #[\Override]
    public function audience(): ?PeopleSetChoice
    {
        return $this->audience;
    }
}
