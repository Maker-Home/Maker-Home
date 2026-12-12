<?php

declare(strict_types=1);

namespace App\Support\BillingSwitch;

use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Support\Tasks\SourceRollDetails;

/**
 * Where one person a membership this system bills covers stands against the import source's roll now
 * (docs/design.md MIG-42): what the source should show of them, whether their record there shows
 * otherwise, and since when that has held as near as the records say.
 */
final readonly class SourceRollEntry
{
    /**
     * @param  Membership  $membership  The membership billed here that covers the person.
     * @param  Person  $person  The person: its holder, or one with a place in the household it covers.
     * @param  SourceRollDetails  $details  What the source should show of them, and the two days compared.
     * @param  bool  $outOfStep  Whether their record at the source, as the last run brought it, shows otherwise.
     * @param  \DateTimeImmutable  $since  The later of the moment its standing last changed and the end of the run that last brought its record; the start of the day it was switched, for one with neither.
     */
    public function __construct(
        public Membership $membership,
        public Person $person,
        public SourceRollDetails $details,
        public bool $outOfStep,
        public \DateTimeImmutable $since,
    ) {}
}
