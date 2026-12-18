<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\MessageState;
use App\Http\Resources\Messages\MessageRecord;
use App\Http\Resources\People\Person as PersonResource;
use App\Models\Broadcasts\Broadcast;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Notifications\MessageRecords;
use App\Support\Audit\AuditReference;
use App\Support\Audit\PersonField;
use App\Support\Audit\PersonFields;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One message the system sent, or tried to (docs/design.md MSG-8, NTF-8, R42): who it was for, the
 * notification it was, the channel, the address or the destination, the transport that took it and its
 * own id for it, its state and when that last changed, when it was sent, and the plain parameters its
 * wording was filled with, and the subject and the text as they were handed to the transport. The kept
 * text is filled in a second time from masked values, each secret parameter written as its name, so no
 * kept subject or body carries a link's secret or a code (LOG-3, SEC-32); a message no transport was handed
 * keeps none. Made and changed only through {@see MessageRecords}.
 *
 * A test an admin sent themselves is marked as one: it is shown as a test and counts toward no cap.
 *
 * Its public id is the idempotency key the transport is given, so a retry never sends it twice. Its
 * `dedupe_key` is a fingerprint of what caused it, the notification, the recipient and the channel, so
 * a hook delivered twice records, and sends, one message.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $person_id Who it was for; null for a post to a destination.
 * @property ?string $notification_key The notification it was.
 * @property Channel $channel
 * @property ?string $address The address it went to, for a person.
 * @property ?string $destination The destination it went to.
 * @property ?int $plugin_id The transport that took it, or was tried.
 * @property ?string $external_message_ref The transport's own id for it, once taken.
 * @property MessageState $state
 * @property CarbonImmutable $state_changed_at When its state last changed.
 * @property ?CarbonImmutable $sent_at When a transport took it.
 * @property string $parameters The plain parameters, as a JSON object.
 * @property string $dedupe_key
 * @property bool $test Whether it was a test an admin sent themselves (NTF-1, R81).
 * @property ?int $broadcast_id The broadcast it is a message of (MSG-4); null for a notification.
 * @property ?string $origin What caused it, as the notification's origin; null for one recorded before it was kept, and for a broadcast's.
 * @property ?string $reply_token_fingerprint The fingerprint of the token a reply to it carries back, for one sent through a transport that receives replies; null otherwise.
 * @property ?string $subject The subject as it was handed to the transport, each secret parameter as its name; null for a short version, one never handed over, and one recorded before content was kept.
 * @property ?string $body The text as it was handed to the transport, each secret parameter as its name; null for one never handed over, and one recorded before content was kept.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('messages')]
#[Fillable(['person_id', 'notification_key', 'channel', 'address', 'destination', 'plugin_id', 'external_message_ref', 'state', 'state_changed_at', 'sent_at', 'parameters', 'dedupe_key', 'test', 'broadcast_id', 'origin', 'reply_token_fingerprint', 'subject', 'body'])]
final class Message extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: the address, the parameters and what it said are a person's details (AUD-9).
     * When its state last changed is excluded: the state's own change is the entry, with its time.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'notification_key' => AuditClass::Ordinary,
            'channel' => AuditClass::Ordinary,
            'address' => AuditClass::Sensitive,
            'destination' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'external_message_ref' => AuditClass::Ordinary,
            'state' => AuditClass::Ordinary,
            'state_changed_at' => AuditClass::Excluded,
            'sent_at' => AuditClass::Ordinary,
            'parameters' => AuditClass::Sensitive,
            'dedupe_key' => AuditClass::Ordinary,
            'test' => AuditClass::Ordinary,
            'broadcast_id' => AuditClass::Ordinary,
            'origin' => AuditClass::Ordinary,
            'reply_token_fingerprint' => AuditClass::Ordinary,
            'subject' => AuditClass::Sensitive,
            'body' => AuditClass::Sensitive,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'broadcast_id' => AuditReference::toRecord(Broadcast::class),
        ];
    }

    /**
     * The trail names the row through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The address a message went to is one of the ways to reach the person it was for, read in the trail
     * by whoever may see both their messages and their contact details today (AUD-7, AUD-9). Its subject
     * and its text are read by whoever may see their messages, as the message's own answer gives them. Its
     * parameters are no field of theirs any answer carries, and nobody reads them.
     */
    #[\Override]
    public static function auditPersonFields(): PersonFields
    {
        return new PersonFields(
            [
                'address' => [new PersonField(MessageRecord::class, 'channel'), new PersonField(PersonResource::class, 'contactPoints')],
                'subject' => [new PersonField(MessageRecord::class, 'subject')],
                'body' => [new PersonField(MessageRecord::class, 'body')],
            ],
            'person_id',
        );
    }

    /**
     * The row key of the person it was for.
     *
     * @throws \LogicException For a post to a destination, which belongs to nobody and no path names.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id ?? throw new \LogicException('A post to a destination belongs to no person.');
    }

    /**
     * The plain parameters.
     *
     * @return array<string, string>
     *
     * @throws \JsonException When the stored text is not JSON, which only a broken row can be.
     */
    public function parameterValues(): array
    {
        $values = json_decode($this->parameters, true, 4, JSON_THROW_ON_ERROR);

        return is_array($values) ? array_map(strval(...), array_filter($values, is_scalar(...))) : [];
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
            'plugin_id' => 'integer',
            'broadcast_id' => 'integer',
            'channel' => Channel::class,
            'state' => MessageState::class,
            'test' => 'boolean',
            'state_changed_at' => 'immutable_datetime',
            'sent_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
