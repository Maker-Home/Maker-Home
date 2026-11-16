<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Enums\System\OrganizationDetail;
use App\Support\Contract\Example;

/**
 * What the organization calls itself, how it counts time and money, which of those nobody has set, the
 * headline of its public home and the line under it, and where a problem with the system's security is
 * reported (docs/design.md OPS-9, SEC-31): all of it settings, which a frontend
 * needs before anyone signs in, and publishes at its own `/.well-known/security.txt`.
 */
#[Example(['name' => 'Organization name', 'timeZone' => 'Etc/UTC', 'currency' => 'USD', 'securityContact' => null, 'headline' => '', 'introduction' => '', 'notSet' => ['name', 'timeZone']])]
final readonly class Organization
{
    /**
     * @param  string  $name  What the organization calls itself.
     * @param  string  $timeZone  An IANA time zone name. Times are shown in it.
     * @param  string  $currency  The ISO 4217 code money is counted in.
     * @param  ?string  $securityContact  Where a problem with the system's security is reported, as a security.txt file's Contact line gives it (RFC 9116): `mailto:` and an address, or an https address. Null while none is set, when no such file is published.
     * @param  string  $headline  The headline of the organization's public home, in its own words: one line of at most 120 characters. Empty while none is set, when a frontend shows the organization's name in its place.
     * @param  string  $introduction  The line under the headline, in the organization's own words: one line of at most 240 characters. Empty while none is set, when a frontend shows a sentence of its own in its place.
     * @param  list<OrganizationDetail>  $notSet  The details nobody has set. Each holds its starting value. Empty when all are set, and in the order of the details.
     */
    public function __construct(
        public string $name,
        public string $timeZone,
        public string $currency,
        public ?string $securityContact,
        public string $headline,
        public string $introduction,
        public array $notSet,
    ) {}
}
