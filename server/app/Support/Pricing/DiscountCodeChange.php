<?php

declare(strict_types=1);

namespace App\Support\Pricing;

use App\Models\People\AffiliationType;
use App\Models\People\Person;

/**
 * A change to a discount code's words, limits and end (docs/design.md PAY-17), never to what it takes
 * off. The affiliation type it is limited to is one of its limits, and whether it applies
 * by itself is changed where it is sent (MEM-23). Each limit that is sent is set, null lifting it; each that is not sent is kept. A code can also be
 * ended at once, and is then never usable again.
 */
final readonly class DiscountCodeChange
{
    /** The limits that can be changed, by the name a change gives each. */
    public const array LIMITS = ['forPersonId', 'usesAllowed', 'usesPerPerson', 'startsOn', 'endsOn', 'affiliationTypeId'];

    /**
     * @param  list<string>  $sent  The limits sent, of {@see self::LIMITS}.
     * @param  ?string  $words  New words; null to keep them.
     * @param  ?Person  $forPerson  The one person who may use it, as the step that resolves input ids found them; null for anyone.
     * @param  ?int  $usesAllowed  How many uses it has in all; null for no limit.
     * @param  ?int  $usesPerPerson  How many uses one person has; null for no limit.
     * @param  ?string  $startsOn  The first day it may be used, `Y-m-d`; never null where it is sent.
     * @param  ?string  $endsOn  The last day it may be used, `Y-m-d`; null for no end.
     * @param  bool  $endsNow  Whether the code is ended at once, for good.
     * @param  ?AffiliationType  $affiliationType  The affiliation type it is limited to, as the step that resolves input ids found it; null for anyone.
     * @param  ?bool  $appliesByItself  Whether it applies to people with that affiliation with no code typed; null to keep it.
     *
     * @throws \InvalidArgumentException When a limit sent is not one of the limits.
     */
    public function __construct(
        public array $sent,
        public ?string $words = null,
        public ?Person $forPerson = null,
        public ?int $usesAllowed = null,
        public ?int $usesPerPerson = null,
        public ?string $startsOn = null,
        public ?string $endsOn = null,
        public bool $endsNow = false,
        public ?AffiliationType $affiliationType = null,
        public ?bool $appliesByItself = null,
    ) {
        foreach ($sent as $limit) {
            if (! in_array($limit, self::LIMITS, true)) {
                throw new \InvalidArgumentException("A discount code has no limit {$limit}.");
            }
        }
    }

    /**
     * Whether a limit was sent, to be set.
     *
     * @param  string  $limit  One of {@see self::LIMITS}.
     */
    public function sets(string $limit): bool
    {
        return in_array($limit, $this->sent, true);
    }
}
