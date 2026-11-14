<?php

declare(strict_types=1);

namespace App\Models\Imports;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkKind;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\ProviderRecord;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Imports\ImportLinks;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * Which local record a source's record became (docs/design.md MIG-3): the source, the kind, the source's
 * own id for the record, and the local record in the column of its kind. It is how a later run finds the
 * record again instead of matching anew, so a run only brings changes. Made only through
 * {@see ImportLinks}; a merge moves a link to the person kept. A link that has ended, with when and why
 * ({@see ImportLinkEnd}), leads nowhere and is kept for the trail and so that its row is used again.
 *
 * @property int $id
 * @property string $public_id
 * @property int $provider_id The import source's provider record.
 * @property ImportLinkKind $kind
 * @property string $source_reference The source's own id for the record.
 * @property ?int $person_id
 * @property ?int $household_id
 * @property ?int $membership_id
 * @property ?CarbonImmutable $ended_at When it ended; null while it leads to its record.
 * @property ?ImportLinkEnd $end_kind Why it ended; null while it leads to its record.
 * @property ?string $tied_chat_account The chat account the import last tied the person of a person's record to; null for none.
 * @property ?string $person_reference For a membership's record, the source's id for the record of the person it is of; null otherwise, or where no run has placed it since the column came.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('import_links')]
#[Fillable(['provider_id', 'kind', 'source_reference', 'person_id', 'household_id', 'membership_id', 'tied_chat_account', 'ended_at', 'end_kind', 'person_reference'])]
final class ImportLink extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. The source's id names nobody by itself; a chat account is sensitive, as
     * the tie itself is.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'provider_id' => AuditClass::Ordinary,
            'kind' => AuditClass::Ordinary,
            'source_reference' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'household_id' => AuditClass::Ordinary,
            'membership_id' => AuditClass::Ordinary,
            'tied_chat_account' => AuditClass::Sensitive,
            'ended_at' => AuditClass::Ordinary,
            'end_kind' => AuditClass::Ordinary,
            'person_reference' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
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
            'provider_id' => AuditReference::toRecord(ProviderRecord::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'household_id' => AuditReference::toRecord(Household::class),
            'membership_id' => AuditReference::toRecord(Membership::class),
        ];
    }

    /**
     * The row key of the local record it names.
     *
     * @throws \LogicException When the column of its kind is empty, which the table's check forbids.
     */
    public function localId(): int
    {
        $id = $this->getAttribute($this->kind->column());
        if (! is_int($id)) {
            throw new \LogicException('A link names the local record of its kind.');
        }

        return $id;
    }

    /**
     * Whether it still leads to its record.
     */
    public function isLive(): bool
    {
        return $this->ended_at === null;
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
            'provider_id' => 'integer',
            'kind' => ImportLinkKind::class,
            'person_id' => 'integer',
            'household_id' => 'integer',
            'membership_id' => 'integer',
            'ended_at' => 'immutable_datetime',
            'end_kind' => ImportLinkEnd::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
