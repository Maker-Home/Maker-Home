<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\PointedHardwareRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\Permissions\RecordRegisteredByPerson;
use App\Enums\AuditClass;
use App\Enums\EventGround\RegistrationState;
use App\Enums\Events\EventPriceFor;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Events\Event;
use App\Models\Events\PricingLevel;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Ledger\Invoice;
use App\Models\PaymentReports\RefundOrder;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Models\Purchases\Purchase;
use App\Services\Registrations\Registrations;
use App\Support\Audit\AuditReference;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A person's registration for an event (docs/design.md EVT-3, EVT-6, EVT-7, AGE-6; proposals N1 and N4 of
 * the plan): the event, the person, who registered them, the price they were given for the seat, the
 * invoice the seat is on, and, for one an admin made, why and whether it was given at no charge. Its
 * moments are facts: made, confirmed, and canceled, with who canceled it, why, and the refund the cancel
 * ordered. Where it stands is worked out from them, never stored, and it takes a seat until it is
 * canceled. Written only through {@see Registrations}.
 *
 * It belongs to its person, whose relationship to a caller the permission function reads (PRM-15): the
 * person reads it as their own, their guardian as a guardian. It is under its event, so an instructor of
 * the event reaches it through the relationship `instructor`, for what that relationship gives (EVT-11).
 *
 * @property int $id
 * @property string $public_id
 * @property int $event_id
 * @property int $person_id Who is registered.
 * @property ?int $registered_by_person_id Who registered them: the person, their guardian or an admin; null
 *                                         for one an integration key registered.
 * @property ?int $registered_by_integration_key_id The integration key that registered them; null for one a
 *                                                  person registered. Exactly one of the two is set.
 * @property int $pricing_level_id The pricing level it was registered as, which it keeps (EVT-43).
 * @property EventPriceFor $price_for Whether the seat was priced as a member's or a nonmember's.
 * @property int $price_amount The seat's price they were given, before any discount and tax, in minor units.
 * @property string $price_currency
 * @property ?int $invoice_id The invoice the seat is on; null for one with nothing to pay.
 * @property bool $without_charge Whether an admin gave it at no charge.
 * @property ?string $reason Why an admin registered the person, in the admin's words; null for one a person made.
 * @property ?CarbonImmutable $confirmed_at When nothing was left to pay for it.
 * @property ?CarbonImmutable $canceled_at When it was canceled, which freed its seat.
 * @property ?int $canceled_by_person_id Who canceled it; null for one the system canceled.
 * @property ?int $canceled_by_integration_key_id The integration key that canceled it, where a key called alone; null otherwise.
 * @property ?string $cancel_reason Why it was canceled, in plain words.
 * @property ?int $refund_order_id The refund the cancel ordered; null for none.
 * @property ?int $purchase_id The purchase that made it, a seat bought before its person was on record or
 *                             with a card not saved; null for one registered otherwise.
 * @property ?CarbonImmutable $address_confirmed_at When the address its purchase's confirmation went to was
 *                                                  proven by the button in it; null until then.
 * @property int $guest_count How many guests it brings, 0 to 8: each takes a seat, and none is named.
 * @property ?CarbonImmutable $completed_at When it was marked completed, by whoever takes its event's
 *                                          attendance; null for one not marked. It takes effect when
 *                                          attendance is submitted (EVT-10).
 * @property ?bool $certification_on_its_way Whether, when it was confirmed, a certification its class's
 *                                           course requires was not held, where it was not an admin's
 *                                           registration past the requirement: on its way by a seat in
 *                                           an earlier class, or no longer (CERT-5); null until it is
 *                                           confirmed.
 * @property ?CarbonImmutable $not_completed_at When it was marked Did not complete: the person came and did not
 *                                              finish, and is granted nothing of the course (EVT-10); null for
 *                                              one not so marked. Never set beside `completed_at`.
 * @property ?string $completion_note Why the person did not complete it, and what is left to do, in the
 *                                    instructor's words, for whoever teaches them next; set exactly where
 *                                    `not_completed_at` is.
 * @property ?CarbonImmutable $completion_took_effect_at When its completion first took effect, so it is
 *                                                       announced once; null for one that never did.
 * @property ?int $event_walk_in_code_id The event walk-in code a registration made with a saved method was made
 *                                       with; null for one made otherwise, and for one a purchase made, which
 *                                       names its code through its purchase (EVT-40).
 * @property ?CarbonImmutable $full_refund_until The moment its full refund ran to when it was canceled, or the
 *                                               moment of the cancel where it had no end then; written once
 *                                               by the cancel and never changed, and null for one live and
 *                                               for one canceled before it was kept (EVT-7, EVT-8).
 * @property ?CarbonImmutable $no_show_acknowledged_at When its person, or their guardian, acknowledged it as
 *                                                     a no-show (EVT-21); null for one not acknowledged.
 * @property ?int $no_show_acknowledged_by_person_id Who acknowledged it; null for one not acknowledged.
 * @property ?CarbonImmutable $no_show_excused_at When an admin excused it as a no-show, so it counts for nothing
 *                                                on the ladder (EVT-21, EVT-22); null for one not excused.
 * @property ?int $no_show_excused_by_person_id Who excused it; null for one not excused.
 * @property ?int $no_show_excused_by_integration_key_id The integration key that excused its no-show, where a key called alone; null otherwise.
 * @property ?string $no_show_excuse_reason Why it was excused, in the admin's words; null for one not excused.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('event_registrations')]
#[Fillable(['event_id', 'pricing_level_id', 'person_id', 'registered_by_person_id', 'price_for', 'price_amount', 'price_currency', 'invoice_id', 'without_charge', 'reason', 'confirmed_at', 'canceled_at', 'canceled_by_person_id', 'canceled_by_integration_key_id', 'cancel_reason', 'refund_order_id', 'purchase_id', 'address_confirmed_at', 'guest_count', 'completed_at', 'certification_on_its_way', 'completion_took_effect_at', 'event_walk_in_code_id', 'full_refund_until', 'no_show_acknowledged_at', 'no_show_acknowledged_by_person_id', 'no_show_excused_at', 'no_show_excused_by_person_id', 'no_show_excused_by_integration_key_id', 'no_show_excuse_reason', 'registered_by_integration_key_id', 'not_completed_at', 'completion_note'])]
final class Registration extends Model implements AuditedRecord, PointedHardwareRecord, RecordOfPerson, RecordRegisteredByPerson
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The columns that name a person, which a merge moves. */
    public const array PERSON_COLUMNS = ['person_id', 'registered_by_person_id', 'canceled_by_person_id'];

    /**
     * The columns that name a person of a no-show, which a merge moves once their migration has run,
     * through the no-shows part's holder.
     */
    public const array NO_SHOW_PERSON_COLUMNS = ['no_show_acknowledged_by_person_id', 'no_show_excused_by_person_id'];

    /**
     * Each column's audit class. An admin's reason is their note for the record of the event, written
     * for a registration and not about the person. Why a no-show was excused, and why a person did not
     * complete the class, may say something personal, so each is sensitive (AUD-9).
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'event_id', 'pricing_level_id', 'person_id', 'registered_by_person_id', 'price_for', 'price_amount', 'price_currency', 'invoice_id', 'without_charge', 'reason', 'confirmed_at', 'canceled_at', 'canceled_by_person_id', 'canceled_by_integration_key_id', 'cancel_reason', 'refund_order_id', 'purchase_id', 'address_confirmed_at', 'guest_count', 'completed_at', 'certification_on_its_way', 'completion_took_effect_at', 'event_walk_in_code_id', 'full_refund_until', 'no_show_acknowledged_at', 'no_show_acknowledged_by_person_id', 'no_show_excused_at', 'no_show_excused_by_person_id', 'no_show_excused_by_integration_key_id', 'registered_by_integration_key_id', 'not_completed_at', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }
        $classes['no_show_excuse_reason'] = AuditClass::Sensitive;
        $classes['completion_note'] = AuditClass::Sensitive;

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
            'pricing_level_id' => AuditReference::toRecord(PricingLevel::class),
            'person_id' => AuditReference::toOwner(Person::class),
            'registered_by_person_id' => AuditReference::toRecord(Person::class),
            'invoice_id' => AuditReference::toRecord(Invoice::class),
            'canceled_by_person_id' => AuditReference::toRecord(Person::class),
            'canceled_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'refund_order_id' => AuditReference::toRecord(RefundOrder::class),
            'purchase_id' => AuditReference::toRecord(Purchase::class),
            'event_walk_in_code_id' => AuditReference::toRecord(EventWalkInCode::class),
            'no_show_acknowledged_by_person_id' => AuditReference::toRecord(Person::class),
            'no_show_excused_by_person_id' => AuditReference::toRecord(Person::class),
            'no_show_excused_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
            'registered_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
    }

    /**
     * Who registered its person for it, as a person and not as an admin (EVT-3): null where its person
     * registered themselves, or an admin or a key did.
     */
    #[\Override]
    public function registrarKey(): ?int
    {
        return $this->reason === null && $this->registered_by_person_id !== null && $this->registered_by_person_id !== $this->person_id ? $this->registered_by_person_id : null;
    }

    /**
     * The event its instructors teach: the one it is for.
     */
    #[\Override]
    public function instructedEventKey(): int
    {
        return $this->event_id;
    }

    /**
     * Where it stands, from its moments.
     */
    public function state(): RegistrationState
    {
        return match (true) {
            $this->canceled_at !== null => RegistrationState::Canceled,
            $this->confirmed_at !== null => RegistrationState::Confirmed,
            default => RegistrationState::AwaitingPayment,
        };
    }

    /**
     * The seat's price they were given.
     */
    public function price(): Money
    {
        return new Money($this->price_amount, $this->price_currency);
    }

    /**
     * Move a column that names the person a merge merges away to the person it keeps (MEM-14), through the
     * audit path.
     *
     * @param  string  $column  One of {@see self::PERSON_COLUMNS} or {@see self::NO_SHOW_PERSON_COLUMNS}.
     * @param  int  $from  The person merged away.
     * @param  int  $to  The person kept.
     *
     * @throws \LogicException When the column names no person, or not the person merged away.
     */
    public function movePerson(string $column, int $from, int $to): void
    {
        if (! in_array($column, [...self::PERSON_COLUMNS, ...self::NO_SHOW_PERSON_COLUMNS], true) || $this->getAttribute($column) !== $from) {
            throw new \LogicException("The column {$column} of a registration does not name the person merged away.");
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
            'pricing_level_id' => 'integer',
            'person_id' => 'integer',
            'registered_by_person_id' => 'integer',
            'price_for' => EventPriceFor::class,
            'price_amount' => 'integer',
            'invoice_id' => 'integer',
            'without_charge' => 'boolean',
            'confirmed_at' => 'immutable_datetime',
            'canceled_at' => 'immutable_datetime',
            'canceled_by_person_id' => 'integer',
            'canceled_by_integration_key_id' => 'integer',
            'refund_order_id' => 'integer',
            'purchase_id' => 'integer',
            'address_confirmed_at' => 'immutable_datetime',
            'guest_count' => 'integer',
            'completed_at' => 'immutable_datetime',
            'not_completed_at' => 'immutable_datetime',
            'certification_on_its_way' => 'boolean',
            'completion_took_effect_at' => 'immutable_datetime',
            'event_walk_in_code_id' => 'integer',
            'full_refund_until' => 'immutable_datetime',
            'no_show_acknowledged_at' => 'immutable_datetime',
            'no_show_acknowledged_by_person_id' => 'integer',
            'no_show_excused_at' => 'immutable_datetime',
            'no_show_excused_by_person_id' => 'integer',
            'no_show_excused_by_integration_key_id' => 'integer',
            'registered_by_integration_key_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
