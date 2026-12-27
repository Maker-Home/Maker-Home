<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationState;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Reference;
use App\Models\People\Person;
use App\Services\Documents\AttachedDocuments;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\References;
use App\Support\Contract\ShownForRecord;
use App\Support\Contract\ShownWith;
use App\Support\PublicId;

/**
 * A person's holding of a certification, as the API gives it (CERT-6, CERT-7, CERT-9, PRM-8):
 * who holds what, where it stands today and the days of its latest period, worked out when asked and never
 * stored (P6), its last grant, how it is refreshed and, once revoked, its revocation.
 *
 * It is given only to a caller who may see the holder's name. The permissions its certification carries,
 * with their summaries, its last use and the roles that need it are given only to a caller who may see the
 * holder's roles, as a role held is (SEC-10). The documents its certification carries come with it while it
 * can still be the holder's (CNT-7). One shape for its read, a row of a list and every write to it.
 */
#[Example(['id' => 'Bs5kD8tL', 'state' => 'current', 'validFrom' => '2030-01-15', 'validUntil' => '2031-01-14', 'renewableFrom' => '2030-12-15', 'renewableUntil' => '2031-02-13', 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z', 'lastUsedAt' => '2030-05-04T18:30:00Z', 'carries' => ['access.tool.use']])]
final readonly class CertificationHolding implements ShownForRecord
{
    /**
     * @param  PublicId  $id  The holding's id.
     * @param  Reference  $person  Who holds it.
     * @param  Reference  $certification  What they hold.
     * @param  CertificationState  $state  Where it stands today, in the organization's time zone.
     * @param  string  $validFrom  The first day of its latest period. After a renewal made early it is ahead of today, the day after the period before it ends.
     * @param  ?string  $validUntil  The last day it counts; null where it never expires.
     * @param  ?string  $renewableFrom  The first day it may be renewed, when it is due for renewal; null where it never expires.
     * @param  ?string  $renewableUntil  The last day it may be renewed, after which it lapses and is earned again from the start; null where it never expires.
     * @param  CertificationGrant  $lastGrant  The grant that gave its latest period.
     * @param  ?CertificationRefresher  $refresher  The certification's refresher program and that program's next session; null where the certification has no refresher program.
     * @param  ?CertificationRevocation  $revocation  When, by whom and why it was revoked; null while it is not.
     * @param  ?\DateTimeInterface  $lastUsedAt  When the holder last did something a permission this holding gives allowed (PRM-8); null where never, and for a certification that carries nothing. Given only to a caller who may see the holder's roles.
     * @param  list<Permission>  $carries  The permissions the certification gives its holder, in the catalogue's order; empty for one that gives none. Given only to a caller who may see the holder's roles.
     * @param  list<CertificationNeededBy>  $neededBy  The roles in use the holder holds that need its certification, in the order they were made (PRM-7); empty for none. Each counts for the holder only while this holding does, unless it carries the global admin permission. Given only to a caller who may see the holder's roles.
     * @param  \DateTimeInterface  $createdAt  When its first grant was made.
     * @param  \DateTimeInterface  $updatedAt  When it last changed: its last grant, or its revocation.
     * @param  list<CarriedPermission>  $carriedPermissions  The same permissions as `carries`, in the catalogue's order, each with its summary, the permission's short words for a member; empty for a certification that gives none. Given only to a caller who may see the holder's roles: the holder sees their own, a guardian none.
     * @param  list<DocumentSummary>  $documents  The documents its certification carries that the caller may read, in the certification's order, the holder's to keep while the holding is current, due for renewal, or expired and still renewable; none once it has lapsed or been revoked (CNT-7, CERT-6).
     * @param  ?Reference  $area  The area its certification belongs to, by its id and name; null for one that belongs to none, which makes it the organization's as a whole (CERT-1).
     * @param  Person  $holder  The holder, whose roles a caller must see to be given the permissions it carries, its last use and the roles that need it; not a field of the answer.
     */
    public function __construct(
        public PublicId $id,
        #[References('person')] public Reference $person,
        #[References('certification')] public Reference $certification,
        #[Derived] public CertificationState $state,
        #[Format(StringFormat::Date)] public string $validFrom,
        #[Format(StringFormat::Date)] #[Derived] public ?string $validUntil,
        #[Format(StringFormat::Date)] #[Derived] public ?string $renewableFrom,
        #[Format(StringFormat::Date)] #[Derived] public ?string $renewableUntil,
        public CertificationGrant $lastGrant,
        #[Derived] public ?CertificationRefresher $refresher,
        public ?CertificationRevocation $revocation,
        #[Derived] #[ShownWith(Permission::SystemRoleView, Permission::SystemRoleMineView)] #[AtMost(AtMost::MOST_IN_RECORD)] public array $neededBy,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        #[ShownWith(Permission::SystemRoleView, Permission::SystemRoleMineView)] #[Derived] public ?\DateTimeInterface $lastUsedAt,
        #[ShownWith(Permission::SystemRoleView, Permission::SystemRoleMineView)] #[AtMost(Permission::class)] public array $carries,
        #[Derived] #[ShownWith(Permission::SystemRoleView, Permission::SystemRoleMineView)] #[AtMost(Permission::class)] public array $carriedPermissions,
        #[Derived] #[AtMost(AttachedDocuments::MOST)] public array $documents,
        #[References('area')] public ?Reference $area,
        private Person $holder,
    ) {}

    /**
     * The holder, of whom the permission that shows what it carries, its last use and the roles that need it is asked.
     */
    #[\Override]
    public function shownFor(): Person
    {
        return $this->holder;
    }
}
