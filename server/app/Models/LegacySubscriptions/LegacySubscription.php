<?php

declare(strict_types=1);

namespace App\Models\LegacySubscriptions;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\LegacySubscriptions\LegacySubscriptionLinkedBy;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\LegacySubscriptions\HeldPayments;
use App\Services\LegacySubscriptions\LegacySubscriptionChanges;
use App\Services\LegacySubscriptions\LegacySubscriptionEnds;
use App\Services\LegacySubscriptions\LegacySubscriptions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A subscription that a payment company runs itself for a membership, recorded here and never run here
 * (docs/design.md section 8.8, PAY-52, PAY-53): its plugin, the company's own id for it, which is empty
 * until the first notice where the import or an admin made it without one, the payer's email address at
 * the company, the person and the membership it pays for, the amount and interval it was made with, how it
 * was linked, and when it ended, with the day and the note an admin gave where one recorded the end. While
 * it has not ended, it is the mark that the membership is billed elsewhere, and holds its renewal here:
 * nothing is stored on the membership (P6). Where a member's move to a saved method stands is worked out
 * from it and the saved method, and nothing is stored for it (PAY-59). Its status, and the amount and
 * interval last seen, are worked out when asked. Written only through the legacy subscriptions part:
 * {@see LegacySubscriptions}, the end of it ({@see LegacySubscriptionEnds}), an admin's change
 * ({@see LegacySubscriptionChanges}) and a held payment assigned ({@see HeldPayments}).
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The plugin whose payment company runs it.
 * @property ?string $provider_reference The payment company's own id for it; null until a notice gives one.
 * @property ?string $payer_email The payer's email address at the payment company, where known.
 * @property int $person_id The person it pays for.
 * @property int $membership_id The membership it pays for.
 * @property ?int $amount The amount it was made with, in minor units; null where none was given.
 * @property ?string $currency
 * @property ?int $interval_months The months it was made to charge for; null where none was given.
 * @property LegacySubscriptionLinkedBy $linked_by
 * @property ?CarbonImmutable $ended_at When its end was recorded: the payment company's own time of a report of it, or when an admin recorded it.
 * @property ?string $ended_on The day, `Y-m-d`, an admin said it ended at the payment company; null where a report gave the end, or none.
 * @property ?string $end_note The admin's note of an end they recorded; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('legacy_subscriptions')]
#[Fillable(['plugin_id', 'provider_reference', 'payer_email', 'person_id', 'membership_id', 'amount', 'currency', 'interval_months', 'linked_by', 'ended_at', 'ended_on', 'end_note'])]
final class LegacySubscription extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the payer's address is a contact detail, so sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'provider_reference' => AuditClass::Ordinary,
            'payer_email' => AuditClass::Sensitive,
            'person_id' => AuditClass::Ordinary,
            'membership_id' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'interval_months' => AuditClass::Ordinary,
            'linked_by' => AuditClass::Ordinary,
            'ended_at' => AuditClass::Ordinary,
            'ended_on' => AuditClass::Ordinary,
            'end_note' => AuditClass::Ordinary,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'person_id' => AuditReference::toRecord(Person::class),
            'membership_id' => AuditReference::toRecord(Membership::class),
        ];
    }

    /**
     * The payment company's reference names the subscription in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['provider_reference'];
    }

    /**
     * The row key of the person it belongs to: the one it pays for.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * Where it stands, from its record: ended once its end is recorded, active otherwise.
     */
    public function status(): LegacySubscriptionStatus
    {
        return $this->ended_at !== null ? LegacySubscriptionStatus::Ended : LegacySubscriptionStatus::Active;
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
            'plugin_id' => 'integer',
            'person_id' => 'integer',
            'membership_id' => 'integer',
            'amount' => 'integer',
            'interval_months' => 'integer',
            'linked_by' => LegacySubscriptionLinkedBy::class,
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
