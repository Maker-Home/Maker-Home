<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Registrations\WaitlistEntryEnd;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Purchases\Purchase;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Registrations\Waitlists;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A place on a session's waitlist (docs/design.md EVT-31): a person's, or an address's alone for one made
 * without signing in, with the seats it asks, the digest of the caller's address it was made from, the
 * offer of a seat while one stands, how many offers it let run out, and how it ended, by whom, with the
 * purchase it opened. Where it stands and its place in line are worked out when asked, never stored.
 * Written only through {@see Waitlists}.
 *
 * It belongs to its person, where it has one, whose relationship to a caller the permission function
 * reads (PRM-15); a place of an address alone belongs to nobody on record and is reached by its link.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_id
 * @property ?int $person_id
 * @property ?string $address The address, lower case, of a place made without signing in; null for a person's.
 * @property string $caller_digest The keyed digest of the caller's address it was made from.
 * @property ?int $pricing_level_id The pricing level it waits for, where its session limits its seats by its levels; null for a place on the session's one list (EVT-31).
 * @property int $quantity The seats it asks, 1 to 9.
 * @property ?CarbonImmutable $offer_expires_at Until when a seat is held for it; null for none offered.
 * @property bool $offer_shared Whether the seat offered goes to the first of every place that takes it.
 * @property ?CarbonImmutable $offer_reminded_at When the reminder of an offer was sent; null for none.
 * @property int $offers_missed How many offers it let run out.
 * @property ?CarbonImmutable $ended_at When it ended; null while it stands.
 * @property ?WaitlistEntryEnd $ended_as How it ended; null while it stands.
 * @property ?int $ended_by_person_id Who ended it; null for none, or for one ended with no person signed in.
 * @property ?int $ended_by_integration_key_id The integration key that ended it, where a key called alone; null otherwise.
 * @property ?int $purchase_id The purchase taking its seat opened; null for none.
 * @property ?CarbonImmutable $opening_told_at When it was told of the seat open now, where everyone waiting is told; null while it is not, and from when the session is full again.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_waitlist_entries')]
#[Fillable(['session_id', 'pricing_level_id', 'person_id', 'address', 'caller_digest', 'quantity', 'offer_expires_at', 'offer_shared', 'offer_reminded_at', 'offers_missed', 'ended_at', 'ended_as', 'ended_by_person_id', 'ended_by_integration_key_id', 'purchase_id', 'opening_told_at'])]
final class SessionWaitlistEntry extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id', 'ended_by_person_id'];

    /**
     * Each column's audit class: the address is a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = ['address' => AuditClass::Sensitive];
        foreach (['public_id', 'session_id', 'pricing_level_id', 'person_id', 'caller_digest', 'quantity', 'offer_expires_at', 'offer_shared', 'offer_reminded_at', 'offers_missed', 'ended_at', 'ended_as', 'ended_by_person_id', 'ended_by_integration_key_id', 'purchase_id', 'opening_told_at', 'created_at', 'updated_at'] as $column) {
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
            'person_id' => AuditReference::toOwner(Person::class),
            'ended_by_person_id' => AuditReference::toRecord(Person::class),
            'ended_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'purchase_id' => AuditReference::toRecord(Purchase::class),
            'pricing_level_id' => AuditReference::toRecord(PricingLevel::class),
        ];
    }

    /**
     * The person it belongs to; 0, which names nobody, for a place of an address alone.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id ?? 0;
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
            throw new \LogicException("The column {$column} of a place on a waitlist does not name the person merged away.");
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
            'person_id' => 'integer',
            'quantity' => 'integer',
            'offer_expires_at' => 'immutable_datetime',
            'offer_shared' => 'boolean',
            'offer_reminded_at' => 'immutable_datetime',
            'offers_missed' => 'integer',
            'ended_at' => 'immutable_datetime',
            'ended_as' => WaitlistEntryEnd::class,
            'ended_by_person_id' => 'integer',
            'ended_by_integration_key_id' => 'integer',
            'purchase_id' => 'integer',
            'pricing_level_id' => 'integer',
            'opening_told_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
