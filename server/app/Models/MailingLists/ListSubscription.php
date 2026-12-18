<?php

declare(strict_types=1);

namespace App\Models\MailingLists;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\MailingLists\ListSubscriptionWay;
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
 * An address's owner choosing to be sent a mailing list, from the moment it was made (docs/design.md MSG-3,
 * MSG-5): a sign-up confirmed from its email, a choice on the page a link to the address opens or on the
 * portal, or the import's record of one. Kept as written: whether the address is on the list is worked out
 * from the last of its subscriptions and its unsubscribes. Made only through {@see ListSubscriptions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $mailing_list_id
 * @property int $message_address_id
 * @property ListSubscriptionWay $way
 * @property ?int $list_subscription_request_id The request it confirmed; null for any other way.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('list_subscriptions')]
#[Fillable(['mailing_list_id', 'message_address_id', 'way', 'list_subscription_request_id'])]
final class ListSubscription extends Model implements AuditedRecord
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
            'mailing_list_id' => AuditClass::Ordinary,
            'message_address_id' => AuditClass::Ordinary,
            'way' => AuditClass::Ordinary,
            'list_subscription_request_id' => AuditClass::Ordinary,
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
            'mailing_list_id' => AuditReference::toRecord(MailingList::class),
            'message_address_id' => AuditReference::toRecord(MessageAddress::class),
            'list_subscription_request_id' => AuditReference::toRecord(ListSubscriptionRequest::class),
        ];
    }

    /**
     * The trail names a subscription through its mailing list (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'mailing_list_id';
    }

    /**
     * A subscription names no person, so a merge moves nothing of it.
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
            'mailing_list_id' => 'integer',
            'message_address_id' => 'integer',
            'way' => ListSubscriptionWay::class,
            'list_subscription_request_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
