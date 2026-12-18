<?php

declare(strict_types=1);

namespace App\Models\Notifications;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Notifications\Channel;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Notifications\NotificationPreferenceRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One person's choice for one notification of the catalogue (docs/design.md NTF-3): the channels they
 * want it on, in the order they want them tried, none where they switched it off, so whether they want it
 * follows from the channels ({@see isWanted()}) and is not stored. A notification they made no
 * choice for has its own defaults, so a row is written only when they choose. Made, changed and removed
 * only through {@see NotificationPreferenceRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id
 * @property string $notification_key The notification's key in the catalogue.
 * @property string $channels The channels' values, in their order, with a space between; empty when not wanted.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('notification_preferences')]
#[Fillable(['person_id', 'notification_key', 'channels'])]
final class NotificationPreference extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: none is a secret or a detail of the person.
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
            'channels' => AuditClass::Ordinary,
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
        return ['person_id' => AuditReference::toRecord(Person::class)];
    }

    /**
     * The trail names a notification preference through its person (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'person_id';
    }

    /**
     * The notification the choice is for names the row in every entry of a change.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['notification_key'];
    }

    /**
     * The row key of the person whose choice it is.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * Whether they want the notification at all: they chose at least one channel for it.
     */
    public function isWanted(): bool
    {
        return $this->channels !== '';
    }

    /**
     * The channels chosen, in their order; a value no channel has any more is left out.
     *
     * @return list<Channel>
     */
    public function chosenChannels(): array
    {
        $chosen = [];
        foreach (explode(' ', $this->channels) as $value) {
            $channel = Channel::tryFrom($value);
            if ($channel !== null) {
                $chosen[] = $channel;
            }
        }

        return $chosen;
    }

    /**
     * How a list of channels is written to the row.
     *
     * @param  list<Channel>  $channels  The channels, in their order.
     */
    public static function written(array $channels): string
    {
        return implode(' ', array_map(static fn (Channel $channel): string => $channel->value, $channels));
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
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
