<?php

declare(strict_types=1);

namespace App\Models\Documents;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\AgreementManagedRecord;
use App\Contracts\Permissions\CertificationStewardedRecord;
use App\Enums\Agreements\AgreementRequiredFor;
use App\Enums\AuditClass;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Documents\DocumentRepository;
use App\Support\PeopleSets\PeopleSetChoice;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A document an admin writes for an audience (docs/design.md CNT-1, CNT-4, CNT-7): its id, its description, who may read it,
 * whether it is listed in the menu, and the moment it was retired. What it says is in its numbered versions
 * ({@see DocumentVersion}), the newest of which is the document as it stands; its files are {@see DocumentFile}s.
 * Who may read it and where it is listed belong to the document and to no version, so changing either writes
 * none, and so does whether it must be signed, with the terms of its signatures: a document that must be signed
 * is an agreement, written by whoever manages agreements and by nobody else ({@see AgreementManagedRecord}).
 * Until the migration that keeps signing has run, the three columns are not there and no document must be
 * signed. A document that goes with certifications, need not be signed and is not in the menu is written by those
 * certifications' stewards as well ({@see CertificationStewardedRecord}); which they are is read by the
 * documents part when first asked, never kept in a column. A retired document is kept with its versions and shown to nobody but the admins who manage documents.
 * Written only through {@see DocumentRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $description What it is for, one line; empty for none. It is the document's, not a version's.
 * @property ?string $audience_set The set of people it is for, a value of {@see PeopleSetKey}; null for everyone.
 * @property ?string $audience_record The public id of the plan or role the set names; null for a set that names none.
 * @property bool $in_menu Whether it is listed on the portal's Documents and links list.
 * @property bool $signing Whether it must be signed: an agreement.
 * @property ?string $signing_holds_memberships_from `Y-m-d`, the first day it holds a membership at pending
 *                                                   until it is signed, which is what it being required for membership
 *                                                   keeps; null for none, and for a document that need not be signed.
 * @property bool $signing_required_for_events Whether every session of a class or an event asks it (AGR-4); false for a document that need not be signed.
 * @property bool $signing_required_for_access Whether every door and tool asks it (AGR-4); false for a document that need not be signed.
 * @property ?int $signing_lifetime_days Whole days a signature counts; null for one that never expires, and for a
 *                                       document that need not be signed.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is shown.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('documents')]
#[Fillable(['description', 'audience_set', 'audience_record', 'in_menu', 'signing', 'signing_holds_memberships_from', 'signing_required_for_events', 'signing_required_for_access', 'signing_lifetime_days', 'retired_at'])]
final class Document extends Model implements AgreementManagedRecord, AuditedRecord, CertificationStewardedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** @var ?list<object> The certifications whose stewards write it, once read; null until then. */
    private ?array $stewards = null;

    /** @var ?Closure(self): list<object> Reads them when first asked; null where nothing was given to read them. */
    private ?Closure $stewardsReader = null;

    /**
     * Each column's audit class: nothing of a document is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'audience_set' => AuditClass::Ordinary,
            'audience_record' => AuditClass::Ordinary,
            'in_menu' => AuditClass::Ordinary,
            'signing' => AuditClass::Ordinary,
            'signing_holds_memberships_from' => AuditClass::Ordinary,
            'signing_required_for_events' => AuditClass::Ordinary,
            'signing_required_for_access' => AuditClass::Ordinary,
            'signing_lifetime_days' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The audience the document names: the set and the record it names, or null for everyone.
     *
     * @throws \ValueError When the stored set is not one the catalogue holds, which no write here makes.
     */
    public function audience(): ?PeopleSetChoice
    {
        return $this->audience_set === null ? null : new PeopleSetChoice(PeopleSetKey::from($this->audience_set), $this->audience_record);
    }

    /**
     * Whether the document must be signed: false while the migration that keeps it is pending, when the column
     * is not there.
     */
    #[\Override]
    public function mustBeSigned(): bool
    {
        return $this->getAttribute('signing') === true;
    }

    /**
     * What it is required for, in the order of {@see AgreementRequiredFor}; none for a document that need not be
     * signed (AGR-4).
     *
     * @return list<AgreementRequiredFor>
     */
    public function requiredFor(): array
    {
        if (! $this->mustBeSigned()) {
            return [];
        }
        $ticks = [
            AgreementRequiredFor::Membership->value => $this->signing_holds_memberships_from !== null,
            AgreementRequiredFor::Events->value => $this->getAttribute('signing_required_for_events') === true,
            AgreementRequiredFor::Access->value => $this->getAttribute('signing_required_for_access') === true,
        ];

        return array_values(array_filter(AgreementRequiredFor::cases(), static fn (AgreementRequiredFor $use): bool => $ticks[$use->value]));
    }

    /**
     * The certifications whose stewards write it, read when first asked by what the documents part gave
     * ({@see readsStewardsBy()}), or as it gave them; none where it gave neither.
     *
     * @return list<object>
     */
    #[\Override]
    public function stewardCertifications(): array
    {
        if ($this->stewards === null && $this->stewardsReader !== null) {
            $this->stewards = ($this->stewardsReader)($this);
        }

        return $this->stewards ?? [];
    }

    /**
     * Say how the certifications whose stewards write it are read when first asked, forgetting any read before.
     *
     * @param  Closure(self): list<object>  $reader  Reads them for the document as it stands.
     */
    public function readsStewardsBy(Closure $reader): static
    {
        $this->stewardsReader = $reader;
        $this->stewards = null;

        return $this;
    }

    /**
     * Say which the certifications whose stewards write it are, read already for a list.
     *
     * @param  list<object>  $certifications  The certifications.
     */
    public function stewardedByThese(array $certifications): static
    {
        $this->stewards = $certifications;

        return $this;
    }

    /**
     * Whether it was told how to read the certifications whose stewards write it, or which they are.
     */
    public function knowsItsStewards(): bool
    {
        return $this->stewards !== null || $this->stewardsReader !== null;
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
            'in_menu' => 'boolean',
            'signing' => 'boolean',
            'signing_required_for_events' => 'boolean',
            'signing_required_for_access' => 'boolean',
            'signing_lifetime_days' => 'integer',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
