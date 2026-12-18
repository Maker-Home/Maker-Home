<?php

declare(strict_types=1);

namespace App\Models\MailingLists;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\MailingLists\ListSubscriptions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A request to join a subscribed mailing list from an address (docs/design.md MSG-3, SEC-14): what the
 * link that confirms it is issued for. It stands until it runs out or is confirmed; confirming it is the
 * address's owner's own act, and only then is the address on the list. Written only through
 * {@see ListSubscriptions}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $mailing_list_id
 * @property int $message_address_id
 * @property CarbonImmutable $expires_at When its link stops confirming it.
 * @property ?CarbonImmutable $confirmed_at When its owner confirmed it; null until then.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('list_subscription_requests')]
#[Fillable(['mailing_list_id', 'message_address_id', 'expires_at', 'confirmed_at'])]
final class ListSubscriptionRequest extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a request is more than the address it names.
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
            'expires_at' => AuditClass::Ordinary,
            'confirmed_at' => AuditClass::Ordinary,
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
        ];
    }

    /**
     * The trail names a request to subscribe through its mailing list (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'mailing_list_id';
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
            'expires_at' => 'immutable_datetime',
            'confirmed_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
