<?php

declare(strict_types=1);

namespace App\Models\SessionRequests;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\SessionRequests\SessionRequestMessageWrittenAs;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\SessionRequests\SessionRequestMessages;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A message about a class suggestion that names an area, which a steward of the area or an admin writes to the
 * person who suggested it (docs/design.md EVT-17, EVT-46): who wrote it, what they were to the suggestion then, and its words.
 * The suggestion's messages are its thread, read newest first; there is no record of a thread. Kept as it was
 * written. Written only through {@see SessionRequestMessages}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_request_id
 * @property ?int $written_by_person_id Who wrote it; null where an integration key wrote it.
 * @property ?int $written_by_integration_key_id The integration key that wrote it, where a key called alone; null otherwise.
 * @property SessionRequestMessageWrittenAs $written_as What the writer was to the suggestion when they wrote.
 * @property string $text What they wrote, as plain text, 1 to 4,000 characters.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_request_messages')]
#[Fillable(['session_request_id', 'written_by_person_id', 'written_by_integration_key_id', 'written_as', 'text'])]
final class SessionRequestMessage extends Model implements AuditedRecord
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
     * Each column's audit class: all ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'session_request_id', 'written_by_person_id', 'written_by_integration_key_id', 'written_as', 'text'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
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
            'session_request_id' => AuditReference::toRecord(SessionRequest::class),
            'written_by_person_id' => AuditReference::toRecord(Person::class),
            'written_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a message on a request through its request (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'session_request_id';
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
            'session_request_id' => 'integer',
            'written_by_person_id' => 'integer',
            'written_by_integration_key_id' => 'integer',
            'written_as' => SessionRequestMessageWrittenAs::class,
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
