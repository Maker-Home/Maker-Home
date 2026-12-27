<?php

declare(strict_types=1);

namespace App\Http\Resources\Certifications;

use App\Contracts\Includes\RecordIncludeName;
use App\Enums\Catalogue\Permission;
use App\Enums\Certifications\CertificationInclude;
use App\Enums\Certifications\RenewalMethod;
use App\Enums\Contract\StringFormat;
use App\Enums\Permissions\GrantedWithin;
use App\Http\Resources\Documents\DocumentSummary;
use App\Http\Resources\Reference;
use App\Http\Resources\Requirements\Requirement;
use App\Models\Certifications\Certification as CertificationRecord;
use App\Services\Documents\AttachedDocuments;
use App\Services\Requirements\Requirements;
use App\Support\Contract\AtMost;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Includes\Included;
use App\Support\PublicId;

/**
 * A certification, as the API gives it (CERT-1, CERT-6, CERT-7, CERT-15, PRM-3, PRM-5): the record
 * that a person has completed something, as an admin defines it, with the permissions it carries. One
 * shape for its read, a row of its list and every write to it; a row leaves out what requires it. It carries
 * documents, such as a tool's procedure, each given to a caller who may read it, and every one to whoever
 * manages the certification (CNT-7, CNT-2), and names what a person must have before it is granted to them.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'CNC router', 'description' => 'May run the CNC router alone.', 'validityDays' => 365, 'validityAppliesFrom' => null, 'renewalOpensDays' => 30, 'renewableDaysAfterExpiry' => 30, 'renewalMethods' => ['refresherProgram'], 'permissions' => ['access.tool.use'], 'permissionsWithin' => 'everywhere', 'retiredAt' => null, 'createdAt' => '2030-01-15T14:05:00Z', 'updatedAt' => '2030-03-02T19:40:00Z', 'includable' => ['holdings'], 'includeWaiting' => []])]
final readonly class Certification
{
    /**
     * @param  PublicId  $id  The certification's id.
     * @param  string  $name  What the organization calls it, 1 to 100 characters.
     * @param  string  $description  What it is, as plain text, up to 2000 characters; empty for none.
     * @param  ?Reference  $area  The area it belongs to, whose steward defines, grants and revokes it; null for none, which makes it the organization's as a whole. It says nothing of what the certification opens.
     * @param  ?int  $validityDays  How many days a period of it lasts, the first day and the last included; null where it never expires.
     * @param  ?string  $validityAppliesFrom  The day a change of the validity period took effect: no holder's period counts its days from before it. Null where the period was never changed.
     * @param  int  $renewalOpensDays  How many days before a period's last day renewal opens, when a holding is due for renewal.
     * @param  int  $renewableDaysAfterExpiry  How many days after a period's last day a holding, expired, can still be renewed, before it lapses.
     * @param  list<RenewalMethod>  $renewalMethods  The ways it may be renewed; empty where it is earned again from the start each time.
     * @param  ?Reference  $program  The program whose completion grants it; null for none.
     * @param  ?Reference  $refresherProgram  The program that refreshes it; null for none.
     * @param  list<Permission>  $permissions  The permissions it holds, as a role does, in the catalogue's order; none for a certification that holds nothing. Only a system admin sets them.
     * @param  ?GrantedWithin  $permissionsWithin  Where the permissions it carries reach: everywhere, the area it belongs to, or each program whose instructor certification it is. Null for a reach stored under a name the catalogue does not hold, which gives nothing until a system admin sets it again.
     * @param  ?\DateTimeInterface  $retiredAt  When it was deleted; null while it is offered. A deleted certification takes no change and is granted to nobody, and its holdings are kept.
     * @param  \DateTimeInterface  $createdAt  When it was defined.
     * @param  \DateTimeInterface  $updatedAt  When it last changed.
     * @param  list<DocumentSummary>  $documents  The documents it carries that the caller may read, in the order they are shown; every one to whoever manages the certification, since they set the list (CNT-7, CNT-2). A holder finds them on its card while it can still be theirs.
     * @param  list<Requirement>  $requirements  What a person must have before it is granted to them, in the order shown: an agreement signed, an ID check on record, or a credential; empty for none.
     * @param  ?CertificationRequiredBy  $requiredBy  The tools, the areas and the programs that require it, those the caller may see. Given by the read alone.
     * @param  ?list<Reference>  $instructorPrograms  The programs not retired whose instructor certification it is (CERT-11), by name. Given by the read alone, and only to a caller who holds the permission to read or to manage every program, as a program gives its own instructor certification; null for anyone else, and in every write's answer.
     * @param  ?array<string, object>  $included  Each include asked for and given, under its name: the first page of its list, in that list's own answer (API-25). Given only by a read that sent `include`, and empty where none was given.
     * @param  ?list<CertificationInclude>  $includable  Every include this caller may be given for this certification, asked for or not, one that waits among them. Given only by a read that sent `include`.
     * @param  ?list<CertificationInclude>  $includeWaiting  The includes asked for that are held back until the caller confirms it is them: by the second factor while their roles' powers are not live, or by a reauthentication. Given only by a read that sent `include`.
     */
    public function __construct(
        public PublicId $id,
        public string $name,
        public string $description,
        #[References('area')] public ?Reference $area,
        public ?int $validityDays,
        #[Format(StringFormat::Date)] public ?string $validityAppliesFrom,
        public int $renewalOpensDays,
        public int $renewableDaysAfterExpiry,
        /** @var list<RenewalMethod> The ways it may be renewed; empty where it is earned again from the start each time. */
        #[AtMost(RenewalMethod::class)] public array $renewalMethods,
        #[References('program')] public ?Reference $program,
        #[References('program')] public ?Reference $refresherProgram,
        /** @var list<Permission> The permissions it holds, as a role does, in the catalogue's order; none for a certification that holds nothing. Only a system admin sets them. */
        #[AtMost(Permission::class)] public array $permissions,
        public ?GrantedWithin $permissionsWithin,
        public ?\DateTimeInterface $retiredAt,
        public \DateTimeInterface $createdAt,
        public \DateTimeInterface $updatedAt,
        #[AtMost(AttachedDocuments::MOST)] public array $documents,
        #[AtMost(Requirements::MOST)] public array $requirements,
        /** @var CertificationRequiredBy The tools, the areas and the programs that require it, those the caller may see. Given by the read alone. */
        #[ReadAlone] #[Derived] public ?CertificationRequiredBy $requiredBy = null,
        /** @var ?list<Reference> The programs not retired whose instructor certification it is (CERT-11), by name. Given by the read alone, and only to a caller who holds the permission to read or to manage every program, as a program gives its own instructor certification; null for anyone else, and in every write's answer. */
        #[ReadAlone] #[Derived] #[References('program')] public ?array $instructorPrograms = null,
        /** @var array<string, object> */
        #[IncludeDependent(CertificationInclude::class)] public ?array $included = null,
        /** @var list<CertificationInclude> */
        #[IncludeDependent(CertificationInclude::class)] public ?array $includable = null,
        /** @var list<CertificationInclude> */
        #[IncludeDependent(CertificationInclude::class)] public ?array $includeWaiting = null,
    ) {}

    /**
     * The certification with what its read gives beside it for the includes named.
     *
     * @param  Included  $included  What the reader of includes gave.
     */
    public function withIncluded(Included $included): self
    {
        return clone ($this, [
            'included' => $included->values,
            'includable' => self::recordIncludes($included->includable),
            'includeWaiting' => self::recordIncludes($included->waiting),
        ]);
    }

    /**
     * The includes of a certification among some names, in their order.
     *
     * @param  list<RecordIncludeName>  $names  The names.
     * @return list<CertificationInclude>
     */
    private static function recordIncludes(array $names): array
    {
        return array_values(array_filter($names, static fn (RecordIncludeName $name): bool => $name instanceof CertificationInclude));
    }

    /**
     * The answer for a certification.
     *
     * @param  CertificationRecord  $certification  The certification, saved.
     * @param  list<Permission>  $permissions  The permissions it holds.
     * @param  ?GrantedWithin  $permissionsWithin  Where they reach; null for a reach stored under a name the catalogue does not hold.
     * @param  list<DocumentSummary>  $documents  The documents it carries, in order.
     * @param  list<Requirement>  $requirements  What a person must have before it is granted to them, in order.
     * @param  ?CertificationRequiredBy  $requiredBy  What requires it; null for a row.
     * @param  ?list<Reference>  $instructorPrograms  The programs whose instructors hold it; null for a row, a write, and a caller who does not read every program.
     */
    public static function of(CertificationRecord $certification, array $permissions, ?GrantedWithin $permissionsWithin, array $documents, array $requirements, ?CertificationRequiredBy $requiredBy = null, ?array $instructorPrograms = null): self
    {
        return new self(
            $certification->publicId(),
            $certification->name,
            $certification->description,
            Reference::ofAny($certification->area_id === null ? null : $certification->area),
            $certification->validity_days,
            $certification->validity_applies_from,
            $certification->renewal_opens_days,
            $certification->renewable_days_after_expiry,
            $certification->renewalMethods(),
            Reference::ofAny($certification->program_id === null ? null : $certification->program),
            Reference::ofAny($certification->refresher_program_id === null ? null : $certification->refresherProgram),
            $permissions,
            $permissionsWithin,
            $certification->retired_at,
            $certification->created_at,
            $certification->updated_at,
            $documents,
            $requirements,
            $requiredBy,
            $instructorPrograms,
        );
    }
}
