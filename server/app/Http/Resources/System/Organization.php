<?php

declare(strict_types=1);

namespace App\Http\Resources\System;

use App\Support\Contract\Example;

/**
 * What the organization calls itself, how it counts time and money, and where a problem with the
 * system's security is reported (docs/design.md OPS-9, SEC-31): all of it settings, which a frontend
 * needs before anyone signs in, and publishes at its own `/.well-known/security.txt`.
 */
#[Example(['name' => 'Organization name', 'timeZone' => 'Etc/UTC', 'currency' => 'USD', 'securityContact' => null])]
final readonly class Organization
{
    /**
     * @param  string  $name  What the organization calls itself.
     * @param  string  $timeZone  An IANA time zone name. Times are shown in it.
     * @param  string  $currency  The ISO 4217 code money is counted in.
     * @param  ?string  $securityContact  Where a problem with the system's security is reported, as a security.txt file's Contact line gives it (RFC 9116): `mailto:` and an address, or an https address. Null while none is set, when no such file is published.
     */
    public function __construct(
        public string $name,
        public string $timeZone,
        public string $currency,
        public ?string $securityContact,
    ) {}
}
