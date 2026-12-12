<?php

declare(strict_types=1);

namespace App\Models\Broadcasts;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\LimitedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Broadcasts\BroadcastChannel;
use App\Enums\Broadcasts\BroadcastStatus;
use App\Enums\Catalogue\HoldingLimitType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Broadcasts\BroadcastRepository;
use App\Support\Audit\AuditReference;
use App\Support\Permissions\GrantLimit;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A broadcast (docs/design.md MSG-4, D102, D206): an admin's message to mailing lists, its name, its long version
 * (a subject and a body, which an email carries) and its short version (a body, which a text and a post to a
 * shared place carry), each empty until it is written, the channels it goes by, who made it, and its one
 * send: when it is to start, who ordered it, and when it started, finished or was canceled. Its status is
 * worked out from those ({@see status()}), never kept. Its lists and its shared places are records of their
 * own. Made, changed and removed only through {@see BroadcastRepository}.
 *
 * Once a send is ordered its words and its lists are not changed, so what was sent is what it says. A
 * holding limited to a mailing list sends a broadcast only where every list of the broadcast is under the
 * caller's limits taken together and the broadcast posts to no shared place (MSG-7, PRM-5): the book tells
 * the broadcast its lists when it reads it.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property ?string $subject The long version's subject; null until it is written.
 * @property ?string $body The long version's body; null until it is written.
 * @property ?string $short_body The short version; null until it is written.
 * @property bool $by_email
 * @property bool $by_text
 * @property bool $by_chat_channel
 * @property ?int $made_by_person_id Who made it; null for a caller who is no person.
 * @property ?int $made_by_integration_key_id The integration key that made it, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $send_at When its send is to start; null while no send is ordered.
 * @property ?int $ordered_by_person_id Who ordered the send; null while none is, or for a caller who is no person.
 * @property ?int $ordered_by_integration_key_id The integration key that ordered the send, where a key called alone; null otherwise.
 * @property ?CarbonImmutable $started_at
 * @property ?CarbonImmutable $finished_at
 * @property ?CarbonImmutable $canceled_at When a send under way was canceled.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('broadcasts')]
#[Fillable(['name', 'subject', 'body', 'short_body', 'by_email', 'by_text', 'by_chat_channel', 'made_by_person_id', 'send_at', 'ordered_by_person_id', 'started_at', 'finished_at', 'canceled_at', 'made_by_integration_key_id', 'ordered_by_integration_key_id'])]
final class Broadcast extends Model implements AuditedRecord, LimitedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** @var ?list<string> The public ids of its lists, as the book read them; null until it did. */
    private ?array $listIds = null;

    /**
     * Each column's audit class: the words are an admin's, and nothing of it is a person's field.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'subject' => AuditClass::Ordinary,
            'body' => AuditClass::Ordinary,
            'short_body' => AuditClass::Ordinary,
            'by_email' => AuditClass::Ordinary,
            'by_text' => AuditClass::Ordinary,
            'by_chat_channel' => AuditClass::Ordinary,
            'made_by_person_id' => AuditClass::Ordinary,
            'send_at' => AuditClass::Ordinary,
            'ordered_by_person_id' => AuditClass::Ordinary,
            'started_at' => AuditClass::Ordinary,
            'finished_at' => AuditClass::Ordinary,
            'canceled_at' => AuditClass::Ordinary,
            'made_by_integration_key_id' => AuditClass::Ordinary,
            'ordered_by_integration_key_id' => AuditClass::Ordinary,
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
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'ordered_by_person_id' => AuditReference::toRecord(Person::class),
            'made_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'ordered_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Where it stands, from its moments.
     */
    public function status(): BroadcastStatus
    {
        return match (true) {
            $this->canceled_at !== null => BroadcastStatus::Canceled,
            $this->finished_at !== null => BroadcastStatus::Sent,
            $this->started_at !== null => BroadcastStatus::Sending,
            $this->send_at !== null => BroadcastStatus::Scheduled,
            default => BroadcastStatus::Draft,
        };
    }

    /**
     * The channels it goes by, in their fixed order.
     *
     * @return list<BroadcastChannel>
     */
    public function channels(): array
    {
        $on = [BroadcastChannel::Email->value => $this->by_email, BroadcastChannel::Text->value => $this->by_text, BroadcastChannel::ChatChannel->value => $this->by_chat_channel];

        return array_values(array_filter(BroadcastChannel::cases(), static fn (BroadcastChannel $channel): bool => $on[$channel->value]));
    }

    /**
     * Tell it the public ids of its lists, as they were read with it.
     *
     * @param  list<string>  $listIds  The ids.
     */
    public function knowLists(array $listIds): void
    {
        $this->listIds = $listIds;
    }

    /**
     * Whether it is under the limits taken together: it goes to at least one list, each of its lists is
     * under one of the limits, and it posts to no shared place. A post reaches whoever is in the place,
     * whatever list they are on, so a broadcast that posts is under no list's limit (MSG-7).
     *
     * @param  list<GrantLimit>  $limits  The limits the caller's holdings carry.
     *
     * @throws \LogicException When its lists were not read with it, which only the book does.
     */
    #[\Override]
    public function isUnderLimits(array $limits): bool
    {
        $listIds = $this->listIds ?? throw new \LogicException('A broadcast is asked about its limits once its lists are read.');
        if ($listIds === [] || $this->by_chat_channel) {
            return false;
        }
        foreach ($listIds as $listId) {
            $covered = array_filter($limits, static fn (GrantLimit $limit): bool => $limit->equals(new GrantLimit(HoldingLimitType::MailingList, $listId)));
            if ($covered === []) {
                return false;
            }
        }

        return true;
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
            'by_email' => 'boolean',
            'by_text' => 'boolean',
            'by_chat_channel' => 'boolean',
            'made_by_person_id' => 'integer',
            'ordered_by_person_id' => 'integer',
            'made_by_integration_key_id' => 'integer',
            'ordered_by_integration_key_id' => 'integer',
            'send_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'finished_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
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
