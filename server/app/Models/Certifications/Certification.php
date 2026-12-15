<?php

declare(strict_types=1);

namespace App\Models\Certifications;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\Certifications\PermissionsWithin;
use App\Enums\Certifications\RenewalMethod;
use App\Models\Areas\Area;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Programs\Program;
use App\Services\Certifications\Certifications;
use App\Services\Certifications\ProgramChannelRemovalColumn;
use App\Support\Areas\AreaChain;
use App\Support\Audit\AuditReference;
use App\Support\Permissions\GrantLimit;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A certification as an admin defines it (docs/design.md CERT-1, CERT-6, CERT-7): the record that a person
 * has completed something, such as the table saw or the orientation, by the name an admin typed. It says
 * how long a period lasts, or that it never expires; how long before a period ends renewal opens, and how
 * long after it ends it can still be renewed; which ways renew it; the program that grants it and the one
 * that refreshes it; and what a person must have to be granted it (CERT-15).
 *
 * It belongs to one area or to none: a holding limited to that area, or to an area above it,
 * reaches it, and one limited to a program reaches it where that program grants or refreshes it (PRM-5).
 * Which area manages it says nothing of what it opens (CERT-2). It is deleted by marking when, and kept,
 * since its holdings name it. Written only through {@see Certifications}.
 *
 * It may hold permissions as a role does (PRM-3), one by one, each a {@see CertificationPermission} row,
 * within one of three limits ({@see PermissionsWithin()}). What a holding of it gives is worked out from these
 * facts when asked, never stored.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name What the organization calls it, 1 to 100 characters.
 * @property string $description Plain text, up to 2000 characters; empty for none.
 * @property ?int $area_id The area it belongs to; null for none, which makes it the organization's as a whole.
 * @property ?int $validity_days How many days a period lasts; null where it never expires.
 * @property ?string $validity_applies_from The day, `Y-m-d`, a change of the validity period took effect: no period counts its days from before it. Null where it was never changed.
 * @property int $renewal_opens_days How many days before a period ends renewal opens.
 * @property int $renewable_days_after_expiry How many days after a period ends it can still be renewed, before it lapses.
 * @property bool $renews_by_refresher_program Whether completing its refresher program renews it.
 * @property bool $renews_by_program Whether completing the program that grants it again renews it.
 * @property bool $renews_by_grant Whether a new grant by hand renews it.
 * @property ?int $program_id The program whose completion grants it; null for none.
 * @property ?int $refresher_program_id The program that refreshes it; null for none.
 * @property ?bool $removes_from_program_channel Whether a person whose holding of it expires or is revoked leaves the channel of the program that grants it; null while the migration that adds it is pending ({@see ProgramChannelRemovalColumn}).
 * @property ?CarbonImmutable $retired_at When it was deleted; null while it is offered.
 * @property ?string $permissions_within Where the permissions it carries reach: null for everywhere, `area` or `program` ({@see PermissionsWithin}).
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 * @property-read ?Area $area
 * @property-read ?Program $program
 * @property-read ?Program $refresherProgram
 */
#[Table('certifications')]
#[Fillable(['name', 'description', 'area_id', 'validity_days', 'validity_applies_from', 'renewal_opens_days', 'renewable_days_after_expiry', 'renews_by_refresher_program', 'renews_by_program', 'renews_by_grant', 'program_id', 'refresher_program_id', 'removes_from_program_channel', 'retired_at', 'permissions_within'])]
final class Certification extends Model implements AuditedRecord, LimitedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The days before a period ends that renewal opens, where an admin gives no other figure. */
    public const int RENEWAL_OPENS_DAYS = 60;

    /** The days after a period ends that it can still be renewed, where an admin gives no other figure. */
    public const int RENEWABLE_DAYS_AFTER_EXPIRY = 90;

    /** The chain of the area it belongs to, where a list read it already for a page; null to read it when asked. */
    private ?AreaChain $chainKnown = null;

    /**
     * Each column's audit class: nothing of a definition is secret or names a person.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'area_id' => AuditClass::Ordinary,
            'validity_days' => AuditClass::Ordinary,
            'validity_applies_from' => AuditClass::Ordinary,
            'renewal_opens_days' => AuditClass::Ordinary,
            'renewable_days_after_expiry' => AuditClass::Ordinary,
            'renews_by_refresher_program' => AuditClass::Ordinary,
            'renews_by_program' => AuditClass::Ordinary,
            'renews_by_grant' => AuditClass::Ordinary,
            'program_id' => AuditClass::Ordinary,
            'refresher_program_id' => AuditClass::Ordinary,
            'removes_from_program_channel' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'permissions_within' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * Where the permissions it carries reach: null for everywhere; false for a value the code no longer
     * knows, which gives nothing, so a rename never widens it.
     */
    public function permissionsWithin(): PermissionsWithin|false|null
    {
        return $this->permissions_within === null ? null : (PermissionsWithin::tryFrom($this->permissions_within) ?? false);
    }

    /**
     * What each reference column refers to.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'area_id' => AuditReference::toRecord(Area::class),
            'program_id' => AuditReference::toRecord(Program::class),
            'refresher_program_id' => AuditReference::toRecord(Program::class),
        ];
    }

    /**
     * The area it belongs to.
     *
     * @return BelongsTo<Area, $this>
     */
    public function area(): BelongsTo
    {
        return $this->belongsTo(Area::class);
    }

    /**
     * The program whose completion grants it.
     *
     * @return BelongsTo<Program, $this>
     */
    public function program(): BelongsTo
    {
        return $this->belongsTo(Program::class);
    }

    /**
     * The program that refreshes it.
     *
     * @return BelongsTo<Program, $this>
     */
    public function refresherProgram(): BelongsTo
    {
        return $this->belongsTo(Program::class, 'refresher_program_id');
    }

    /**
     * The ways it may be renewed, in the order of the enum's cases.
     *
     * @return list<RenewalMethod>
     */
    public function renewalMethods(): array
    {
        $on = [
            RenewalMethod::RefresherProgram->value => $this->renews_by_refresher_program,
            RenewalMethod::Program->value => $this->renews_by_program,
            RenewalMethod::Grant->value => $this->renews_by_grant,
        ];

        return array_values(array_filter(RenewalMethod::cases(), static fn (RenewalMethod $method): bool => $on[$method->value]));
    }

    /**
     * Keep the chain of the area it belongs to, read already with the chains of the other certifications of
     * a page, so asking whether it is under a limit reads nothing more.
     *
     * @param  AreaChain  $chain  The chain of its area.
     */
    public function knowChain(AreaChain $chain): void
    {
        $this->chainKnown = $chain;
    }

    /**
     * Whether it is under the limits taken together: a limit to the area it belongs to or to an area
     * above that, or a limit to the program that grants it or the one that refreshes it. One of
     * no area and tied to no program is under none, so only a caller who holds the permission for every
     * record reaches it.
     *
     * @param  list<GrantLimit>  $limits  The limits the caller's holdings carry.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        $names = [];
        if ($this->area_id !== null && $this->area !== null) {
            $chain = $this->chainKnown !== null && ($this->chainKnown->areas[0] ?? null)?->id === $this->area_id ? $this->chainKnown : $this->area->chain();
            foreach ($chain->publicIds() as $areaId) {
                $names[] = new GrantLimit(HoldingLimitType::Area, $areaId);
            }
        }
        foreach ([$this->program_id === null ? null : $this->program, $this->refresher_program_id === null ? null : $this->refresherProgram] as $program) {
            if ($program !== null) {
                $names[] = new GrantLimit(HoldingLimitType::Program, $program->public_id);
            }
        }
        foreach ($names as $name) {
            foreach ($limits as $limit) {
                if ($limit->equals($name)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The columns' PHP types.
     *
     * @return array<string, string>
     */
    #[\Override]
    protected function casts(): array
    {
        return [
            'area_id' => 'integer',
            'validity_days' => 'integer',
            'renewal_opens_days' => 'integer',
            'renewable_days_after_expiry' => 'integer',
            'renews_by_refresher_program' => 'boolean',
            'renews_by_program' => 'boolean',
            'renews_by_grant' => 'boolean',
            'program_id' => 'integer',
            'refresher_program_id' => 'integer',
            'removes_from_program_channel' => 'boolean',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * The record's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The name a reference gives it.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name;
    }
}
