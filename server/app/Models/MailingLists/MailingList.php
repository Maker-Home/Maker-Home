<?php

declare(strict_types=1);

namespace App\Models\MailingLists;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Catalogue\HoldingLimitType;
use App\Enums\MailingLists\MailingListCharge;
use App\Enums\MailingLists\MailingListType;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\MailingLists\MailingListRepository;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Permissions\GrantLimit;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A mailing list (docs/design.md MSG-3, MIG-25): its name and what it is for; its type, a computed list
 * naming the set of people it is, with the plan or role the set names, or a subscribed list, which says
 * whether the public may ask to join it; which system is in charge of it; and when it was retired. Who is
 * on it is never kept here: a computed list is worked out from the set when it is used, and a subscribed
 * one from its subscriptions and the unsubscribes. Written only through {@see MailingListRepository}.
 *
 * A holding limited to one list gives what it gives on that list alone (MSG-7, PRM-5).
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property string $description
 * @property MailingListType $type
 * @property ?PeopleSetKey $people_set The set a computed list is; null for a subscribed list.
 * @property ?string $people_set_record The public id of the plan or role the set names; null for none.
 * @property bool $open_to_public Whether the public may ask to join it: a subscribed list only.
 * @property MailingListCharge $in_charge
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is in use.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('mailing_lists')]
#[Fillable(['name', 'description', 'type', 'people_set', 'people_set_record', 'open_to_public', 'in_charge', 'retired_at'])]
final class MailingList extends Model implements AuditedRecord, LimitedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a list is a person's.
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
            'type' => AuditClass::Ordinary,
            'people_set' => AuditClass::Ordinary,
            'people_set_record' => AuditClass::Ordinary,
            'open_to_public' => AuditClass::Ordinary,
            'in_charge' => AuditClass::Ordinary,
            'retired_at' => AuditClass::Ordinary,
            'created_at' => AuditClass::Ordinary,
            'updated_at' => AuditClass::Ordinary,
        ];
    }

    /**
     * The set of people a computed list is; null for a subscribed list.
     */
    public function peopleSet(): ?PeopleSetChoice
    {
        return $this->people_set === null ? null : new PeopleSetChoice($this->people_set, $this->people_set_record);
    }

    /**
     * Whether the list is under the limits taken together: a list is under a limit to itself.
     *
     * @param  list<GrantLimit>  $limits  The limits the caller's holdings carry.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        foreach ($limits as $limit) {
            if ($limit->equals(new GrantLimit(HoldingLimitType::MailingList, $this->public_id))) {
                return true;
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
            'type' => MailingListType::class,
            'people_set' => PeopleSetKey::class,
            'open_to_public' => 'boolean',
            'in_charge' => MailingListCharge::class,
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
