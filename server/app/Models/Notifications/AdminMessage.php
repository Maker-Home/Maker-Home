<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Notifications\AdminMessageSentAs;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Notifications\AdminMessages;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A message an admin wrote to one person from the person's page (ADM-2, MSG-8): to whom, who wrote it, its
 * words, whether it was sent as the admin or as the organization's general sender, and the words the person
 * was shown as its sender, kept as a mail's From line is kept with it. It is the origin its deliveries
 * carry, so whether the person was reached, and how each channel stands, are the messages of that origin
 * and are not kept here (P6). Kept as it was written. Written only through {@see AdminMessages}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The person written to.
 * @property ?int $written_by_person_id Who wrote it; null where an integration key wrote it.
 * @property ?int $written_by_integration_key_id The integration key that wrote it, where a key called alone;
 *                                               null otherwise.
 * @property string $text What they wrote, as plain text, 1 to 4,000 characters.
 * @property AdminMessageSentAs $sent_as Whom it was sent as.
 * @property string $sender_shown The words the person was shown as its sender.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('admin_messages')]
#[Fillable(['person_id', 'written_by_person_id', 'written_by_integration_key_id', 'text', 'sent_as', 'sender_shown'])]
final class AdminMessage extends Model implements AuditedRecord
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
     * Each column's audit class: all ordinary, and who it is to and who wrote it are references.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'written_by_person_id' => AuditClass::Ordinary,
            'written_by_integration_key_id' => AuditClass::Ordinary,
            'text' => AuditClass::Ordinary,
            'sent_as' => AuditClass::Ordinary,
            'sender_shown' => AuditClass::Ordinary,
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
            'person_id' => AuditReference::toRecord(Person::class),
            'written_by_person_id' => AuditReference::toRecord(Person::class),
            'written_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a message from an admin through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['person_id', 'written_by_person_id'];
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
            'person_id' => 'integer',
            'written_by_person_id' => 'integer',
            'written_by_integration_key_id' => 'integer',
            'sent_as' => AdminMessageSentAs::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
