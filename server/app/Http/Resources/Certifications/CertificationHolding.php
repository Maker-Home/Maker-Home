<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Certifications\CertificationState;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Roles\PersonSummary;
use App\Support\Contract\Format;
use App\Support\PublicId;

/**
 * A person's holding of a certification, as the API gives it (docs/design.md CERT-6, CERT-7, CERT-9,
 * CERT-10): who holds what, where it stands today and the days of its latest period, worked out when asked
 * and never stored (P6), its last grant, how it is refreshed and, once revoked, its revocation. It is given only to a caller who
 * may see the holder's name. One shape for its read, a row of a list and every write to it.
 */
final readonly class CertificationHolding
{
    /**
     * @param  PublicId  $id  The holding's id.
     * @param  PersonSummary  $person  Who holds it.
     * @param  CertificationSummary  $certification  What they hold.
     * @param  CertificationState  $state  Where it stands today, in the organization's time zone.
     * @param  string  $validFrom  The first day of its latest period. After a renewal made early it is ahead of today, the day after the period before it ends.
     * @param  ?string  $validUntil  The last day it counts; null where it never expires.
     * @param  ?string  $renewableFrom  The first day it may be renewed, when it is due for renewal; null where it never expires.
     * @param  ?string  $renewableUntil  The last day it may be renewed, after which it lapses and is earned again from the start; null where it never expires.
     * @param  CertificationGrant  $lastGrant  The grant that gave its latest period.
     * @param  ?CertificationRefresher  $refresher  The certification's refresher course and that course's next class; null where the certification has no refresher course.
     * @param  ?CertificationRevocation  $revocation  When, by whom and why it was revoked; null while it is not.
     * @param  \DateTimeInterface  $createdAt  When its first grant was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed: its last grant, or its revocation.
     */
    public function __construct(
        public PublicId $id,
        public PersonSummary $person,
        public CertificationSummary $certification,
        public CertificationState $state,
        #[Format(StringFormat::Date)] public string $validFrom,
        #[Format(StringFormat::Date)] public ?string $validUntil,
        #[Format(StringFormat::Date)] public ?string $renewableFrom,
        #[Format(StringFormat::Date)] public ?string $renewableUntil,
        public CertificationGrant $lastGrant,
        public ?CertificationRefresher $refresher,
        public ?CertificationRevocation $revocation,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
    ) {}
}
