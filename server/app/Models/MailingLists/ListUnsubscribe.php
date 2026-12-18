<?php

declare(strict_types=1);

namespace App\Models\MailingLists;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\MailingLists\ListUnsubscribeWay;
use App\Models\Broadcasts\Broadcast;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * An address unsubscribed, from one mailing list or from every one (docs/design.md MSG-5, MSG-11; decision
 * 47 of the plan): kept by the address, for ever, never changed and never removed, whoever the address
 * belongs to. It wins over every list it covers: the address is sent none of them, a computed list's
 * included, until its owner chooses one again by an act of their own made after it. Made only through
 * {@see ListSubscriptions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $message_address_id
 * @property ?int $mailing_list_id The list; null for every list.
 * @property ListUnsubscribeWay $way
 * @property ?int $broadcast_id The broadcast whose email carried the link it was made from (MSG-4); null for any other.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('list_unsubscribes')]
#[Fillable(['message_address_id', 'mailing_list_id', 'way', 'broadcast_id'])]
final class ListUnsubscribe extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of it is more than the address it names.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'message_address_id' => AuditClass::Ordinary,
            'mailing_list_id' => AuditClass::Ordinary,
            'way' => AuditClass::Ordinary,
            'broadcast_id' => AuditClass::Ordinary,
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
            'message_address_id' => AuditReference::toRecord(MessageAddress::class),
            'mailing_list_id' => AuditReference::toRecord(MailingList::class),
            'broadcast_id' => AuditReference::toRecord(Broadcast::class),
        ];
    }

    /**
     * The trail names an unsubscribe through its mailing list (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'mailing_list_id';
    }

    /**
     * An unsubscribe names no person, so a merge moves nothing of it.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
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
            'message_address_id' => 'integer',
            'mailing_list_id' => 'integer',
            'broadcast_id' => 'integer',
            'way' => ListUnsubscribeWay::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
