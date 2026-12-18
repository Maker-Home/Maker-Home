<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Registrations\RegistrationMessageArrivedBy;
use App\Enums\Registrations\RegistrationMessageWrittenAs;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Notifications\Message;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Registrations\RegistrationMessages;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A message about a registration, between its person's side and the instructors of its class (docs/design.md
 * EVT-46): who wrote it, what they were to the registration then, how it arrived, and its words. The
 * registration's messages are its thread, read newest first; there is no record of a thread. Kept as it was
 * written. Written only through {@see RegistrationMessages}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $registration_id
 * @property ?int $written_by_person_id Who wrote it; null where an integration key wrote it.
 * @property ?int $written_by_integration_key_id The integration key that wrote it, where a key called alone; null otherwise.
 * @property RegistrationMessageWrittenAs $written_as What the writer was to the registration when they wrote.
 * @property RegistrationMessageArrivedBy $arrived_by How it arrived.
 * @property ?int $in_reply_to_message_id The message of the system it answers, for one that arrived as a reply; null otherwise.
 * @property string $text What they wrote, as plain text, 1 to 4,000 characters.
 * @property int $attachments_dropped How many attachments the reply carried, none of which is kept.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('registration_messages')]
#[Fillable(['registration_id', 'written_by_person_id', 'written_by_integration_key_id', 'written_as', 'arrived_by', 'in_reply_to_message_id', 'text', 'attachments_dropped'])]
final class RegistrationMessage extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /** The most characters a message holds. */
    public const int MOST_CHARACTERS = 4000;

    /**
     * Each column's audit class: all ordinary, and who wrote it is a reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'registration_id' => AuditClass::Ordinary,
            'written_by_person_id' => AuditClass::Ordinary,
            'written_by_integration_key_id' => AuditClass::Ordinary,
            'written_as' => AuditClass::Ordinary,
            'arrived_by' => AuditClass::Ordinary,
            'in_reply_to_message_id' => AuditClass::Ordinary,
            'text' => AuditClass::Ordinary,
            'attachments_dropped' => AuditClass::Ordinary,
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
            'registration_id' => AuditReference::toRecord(Registration::class),
            'written_by_person_id' => AuditReference::toRecord(Person::class),
            'written_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'in_reply_to_message_id' => AuditReference::toRecord(Message::class),
        ];
    }

    /**
     * The trail names a message about a registration through its registration (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'registration_id';
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['written_by_person_id'];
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
            'registration_id' => 'integer',
            'written_by_person_id' => 'integer',
            'written_by_integration_key_id' => 'integer',
            'written_as' => RegistrationMessageWrittenAs::class,
            'arrived_by' => RegistrationMessageArrivedBy::class,
            'in_reply_to_message_id' => 'integer',
            'attachments_dropped' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
