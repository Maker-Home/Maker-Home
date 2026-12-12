<?php

declare(strict_types=1);

namespace App\Models\EventListings;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\Event;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\EventListings\EventListingRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One listing of an event at one place it is posted to (docs/design.md EVT-13, EVT-38): the place is a
 * plugin, an event publisher or a message transport that posts to a shared place. A run of repeats has one
 * listing, its first event's. It keeps what the place was last told: the place's own id for the listing and
 * its address there, a digest of what was posted, when, and who marked it posted by hand (a person or an
 * integration key; neither for the system), when it was canceled there, whether the place takes it only by
 * hand, the words of the last failure, and the round, which a switch back on raises. Whether it is due,
 * waits or failed is worked out ({@see EventListingRepository}), never kept. Written only through
 * {@see EventListingRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id The event, the first of its run for a run of repeats.
 * @property int $plugin_id The place's plugin.
 * @property ?bool $chosen_posted What whoever manages the event chose for the place; null follows the default.
 * @property ?string $outside_reference The place's own id for the listing; null until a publisher posted it, and always for a message transport.
 * @property ?string $address The listing's address at the place; null where none is known.
 * @property ?string $posted_digest The digest of what was last posted; null until it is posted.
 * @property ?CarbonImmutable $posted_at When it was last posted, changed or canceled at the place.
 * @property ?int $posted_by_person_id Who marked it posted by hand, where a person did.
 * @property ?int $posted_by_integration_key_id The integration key that marked it posted, where a key called alone.
 * @property ?CarbonImmutable $canceled_at When it was canceled at the place.
 * @property bool $by_hand Whether the place takes it only by hand, so it waits for a person when something is due.
 * @property ?string $failure The words of the last failure; null when the last call went through.
 * @property int $round Raised each time a place switched off for the event is switched back on, so it is posted afresh.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_listings')]
#[Fillable(['event_id', 'plugin_id', 'chosen_posted', 'outside_reference', 'address', 'posted_digest', 'posted_at', 'posted_by_person_id', 'posted_by_integration_key_id', 'canceled_at', 'by_hand', 'failure', 'round'])]
final class EventListing extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['posted_by_person_id'];

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'event_id', 'plugin_id', 'chosen_posted', 'outside_reference', 'address', 'posted_digest', 'posted_at', 'posted_by_person_id', 'posted_by_integration_key_id', 'canceled_at', 'by_hand', 'failure', 'round', 'created_at', 'updated_at'] as $column) {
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
            'event_id' => AuditReference::toRecord(Event::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'posted_by_person_id' => AuditReference::toRecord(Person::class),
            'posted_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * Move a column that names the person a merge merges away to the person it keeps (MEM-14), through the
     * audit path.
     *
     * @param  string  $column  One of {@see self::PERSON_COLUMNS}.
     * @param  int  $from  The person merged away.
     * @param  int  $to  The person kept.
     *
     * @throws \LogicException When the column names no person, or not the person merged away.
     */
    public function movePerson(string $column, int $from, int $to): void
    {
        if (! in_array($column, self::PERSON_COLUMNS, true) || $this->getAttribute($column) !== $from) {
            throw new \LogicException("The column {$column} of an event listing does not name the person merged away.");
        }
        $this->setAttribute($column, $to);
        $this->save();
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
            'event_id' => 'integer',
            'plugin_id' => 'integer',
            'chosen_posted' => 'boolean',
            'posted_at' => 'immutable_datetime',
            'posted_by_person_id' => 'integer',
            'posted_by_integration_key_id' => 'integer',
            'canceled_at' => 'immutable_datetime',
            'by_hand' => 'boolean',
            'round' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
