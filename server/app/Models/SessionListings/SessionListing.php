<?php

declare(strict_types=1);

namespace App\Models\SessionListings;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Sessions\Session;
use App\Services\SessionListings\SessionListingRepository;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One listing of a session at one place it is posted to (docs/design.md EVT-13, EVT-38): the place is a
 * plugin, a session publisher or a message transport that posts to a destination. A run of repeats has one
 * listing, its first session's. It keeps what the place was last told: the place's own id for the listing and
 * its URL there, a digest of what was posted, when, and who marked it posted by hand (a person or an
 * integration key; neither for the system), when it was canceled there, whether the place takes it only by
 * hand, the words of the last failure, and the round, which a switch back on raises. Whether it is due,
 * waits or failed is worked out ({@see SessionListingRepository}), never kept. Written only through
 * {@see SessionListingRepository}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id The session, the first of its run for a run of repeats.
 * @property int $plugin_id The place's plugin.
 * @property ?bool $chosen_posted What whoever manages the session chose for the place; null follows the default.
 * @property ?string $external_reference The place's own id for the listing; null until a publisher posted it, and always for a message transport.
 * @property ?string $url The listing's URL at the place; null where none is known.
 * @property ?string $posted_digest The digest of what was last posted; null until it is posted.
 * @property ?CarbonImmutable $posted_at When it was last posted, changed or canceled at the place.
 * @property ?int $posted_by_person_id Who marked it posted by hand, where a person did.
 * @property ?int $posted_by_integration_key_id The integration key that marked it posted, where a key called alone.
 * @property ?CarbonImmutable $canceled_at When it was canceled at the place.
 * @property bool $by_hand Whether the place takes it only by hand, so it waits for a person when something is due.
 * @property ?string $failure The words of the last failure; null when the last call went through.
 * @property int $round Raised each time a place switched off for the session is switched back on, so it is posted afresh.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_listings')]
#[Fillable(['session_id', 'plugin_id', 'chosen_posted', 'external_reference', 'url', 'posted_digest', 'posted_at', 'posted_by_person_id', 'posted_by_integration_key_id', 'canceled_at', 'by_hand', 'failure', 'round'])]
final class SessionListing extends Model implements AuditedRecord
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
        foreach (['public_id', 'session_id', 'plugin_id', 'chosen_posted', 'external_reference', 'url', 'posted_digest', 'posted_at', 'posted_by_person_id', 'posted_by_integration_key_id', 'canceled_at', 'by_hand', 'failure', 'round'] as $column) {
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
            'session_id' => AuditReference::toRecord(Session::class),
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'posted_by_person_id' => AuditReference::toRecord(Person::class),
            'posted_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The trail names a listing of a session through its session (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'session_id';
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
            'session_id' => 'integer',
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
