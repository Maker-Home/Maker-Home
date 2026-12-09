<?php

declare(strict_types=1);

namespace App\Models\InstructorPay;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\InstructorPay\FlatPayPer;
use App\Enums\InstructorPay\InstructorEarningType;
use App\Enums\InstructorPay\PaidHours;
use App\Enums\InstructorPay\PayArrangementType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Events\Event;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\People\Person;
use App\Services\InstructorPay\InstructorEarnings;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Audit\AuditReference;
use App\Support\InstructorPay\EarningFacts;
use App\Support\InstructorPay\PayTerms;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A line of what one instructor earned for one class (docs/design.md INS-4, INS-5, P7): a `pay` line,
 * worked out when the class's attendance was submitted, or a `correction`, which names the line it
 * corrects and says why, worked out again after a fact changed or made by the treasurer. Its amount has
 * its sign. A line the system worked out keeps the facts it was worked from; one made by hand keeps none.
 * Kept as written: a correction is a new line, and a merge of two people moves a column that names a person
 * and changes nothing else. Written only through {@see InstructorEarnings}. Its status is worked out from
 * its approval ({@see InstructorEarningApproval}).
 *
 * It belongs to its instructor, so a person reaches their own (PRM-15).
 *
 * @property int $id
 * @property string $public_id
 * @property int $person_id The instructor.
 * @property ?int $event_id The class; null only for a reimbursement line whose request names none (INS-4).
 * @property InstructorEarningType $type
 * @property int $amount In minor units, with its sign: a `pay` line is never below nothing.
 * @property string $currency
 * @property ?int $corrects_earning_id The line a correction corrects; null for a `pay` line.
 * @property ?string $reason Why a correction was made; null for a `pay` line.
 * @property ?int $made_by_person_id The treasurer who made a correction by hand; null for a line the system worked out and one a key made.
 * @property ?int $made_by_integration_key_id The integration key that made a correction; null for any other line.
 * @property bool $worked_out Whether the system worked it out, with its facts.
 * @property ?string $terms_type The type of the terms applied; null for a line made by hand.
 * @property ?int $terms_amount The terms' amount, in the line's currency; null where the terms state none.
 * @property ?string $terms_per What a flat amount was for; null for any other type.
 * @property ?string $terms_hours Which hours were counted; null for any other type.
 * @property ?int $terms_percent The percent of the fees; null for any other type.
 * @property ?bool $terms_materials_fee_counts Whether the materials fee was counted; null for any other type.
 * @property ?int $meetings How many meetings the class had.
 * @property ?int $scheduled_seconds The meetings' scheduled lengths, added up.
 * @property ?int $taught_seconds What the instructor taught.
 * @property ?int $head_count The people who came, each once, with their guests.
 * @property ?int $fees_collected The fees collected before tax and after refunds, in minor units.
 * @property ?int $share_percent The instructor's percent of what the class earned.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('instructor_earnings')]
#[Fillable(['person_id', 'event_id', 'type', 'amount', 'currency', 'corrects_earning_id', 'reason', 'made_by_person_id', 'made_by_integration_key_id', 'worked_out', 'terms_type', 'terms_amount', 'terms_per', 'terms_hours', 'terms_percent', 'terms_materials_fee_counts', 'meetings', 'scheduled_seconds', 'taught_seconds', 'head_count', 'fees_collected', 'share_percent'])]
final class InstructorEarning extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;

    /**
     * A new line, not yet saved.
     *
     * @param  Person|int  $person  The instructor, or their row key.
     * @param  ?Event  $event  The class; null only for a reimbursement line of a request that names none.
     * @param  InstructorEarningType  $type  Its type.
     * @param  Money  $amount  Its amount, with its sign.
     * @param  ?EarningFacts  $facts  What the system worked it out from; null for a line made by hand.
     * @param  ?self  $corrects  The line a correction corrects.
     * @param  ?string  $reason  Why a correction is made.
     * @param  array<string, ?int>  $madeBy  Who made a correction by hand, as the pair of columns that keep it, from
     *                                       {@see KeyColumns::columns()}; none for the system.
     */
    public static function line(Person|int $person, ?Event $event, InstructorEarningType $type, Money $amount, ?EarningFacts $facts, ?self $corrects = null, ?string $reason = null, array $madeBy = []): self
    {
        $line = new self([
            'person_id' => $person instanceof Person ? $person->id : $person,
            'event_id' => $event?->id,
            'type' => $type,
            'amount' => $amount->amount,
            'currency' => $amount->currency,
            'corrects_earning_id' => $corrects?->id,
            'reason' => $reason,
            'made_by_person_id' => null,
            'worked_out' => $facts !== null,
            ...$madeBy,
        ]);
        if ($facts !== null) {
            $line->fill([
                'terms_type' => $facts->terms->type->value,
                'terms_amount' => $facts->terms->amount?->amount,
                'terms_per' => $facts->terms->per?->value,
                'terms_hours' => $facts->terms->hours?->value,
                'terms_percent' => $facts->terms->percent,
                'terms_materials_fee_counts' => $facts->terms->materialsFeeCounts,
                'meetings' => $facts->meetings,
                'scheduled_seconds' => $facts->scheduledSeconds,
                'taught_seconds' => $facts->taughtSeconds,
                'head_count' => $facts->headCount,
                'fees_collected' => $facts->feesCollected,
                'share_percent' => $facts->percent,
            ]);
        }

        return $line;
    }

    /**
     * Whether someone made it by hand, a person or an integration key, and not the system. A line read while
     * the column that keeps a key is not there yet has none.
     */
    public function madeByHand(): bool
    {
        return $this->made_by_person_id !== null || $this->madeByKey() !== null;
    }

    /**
     * The row key of the integration key that made it; null for any other line, and for every line read
     * while the column that keeps a key is not there yet.
     */
    public function madeByKey(): ?int
    {
        $key = $this->getAttribute('made_by_integration_key_id');

        return is_int($key) ? $key : null;
    }

    /**
     * Its amount.
     */
    public function money(): Money
    {
        return new Money($this->amount, $this->currency);
    }

    /**
     * The facts the system worked it out from; null for a line made by hand.
     */
    public function facts(): ?EarningFacts
    {
        if (! $this->worked_out || $this->terms_type === null) {
            return null;
        }
        $terms = new PayTerms(
            PayArrangementType::from($this->terms_type),
            $this->terms_amount === null ? null : new Money($this->terms_amount, $this->currency),
            $this->terms_per === null ? null : FlatPayPer::from($this->terms_per),
            $this->terms_hours === null ? null : PaidHours::from($this->terms_hours),
            $this->terms_percent,
            $this->terms_materials_fee_counts,
        );

        return new EarningFacts($terms, (int) $this->meetings, (int) $this->scheduled_seconds, (int) $this->taught_seconds, (int) $this->head_count, (int) $this->fees_collected, (int) $this->share_percent);
    }

    /**
     * Each column's audit class: nothing here is a secret or a contact detail.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'person_id', 'event_id', 'type', 'amount', 'currency', 'corrects_earning_id', 'reason', 'made_by_person_id', 'made_by_integration_key_id', 'worked_out', 'terms_type', 'terms_amount', 'terms_per', 'terms_hours', 'terms_percent', 'terms_materials_fee_counts', 'meetings', 'scheduled_seconds', 'taught_seconds', 'head_count', 'fees_collected', 'share_percent', 'created_at', 'updated_at'] as $column) {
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
            'person_id' => AuditReference::toRecord(Person::class),
            'event_id' => AuditReference::toRecord(Event::class),
            'corrects_earning_id' => AuditReference::toRecord(self::class),
            'made_by_person_id' => AuditReference::toRecord(Person::class),
            'made_by_integration_key_id' => AuditReference::toRecord(IntegrationKey::class),
        ];
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['person_id', 'made_by_person_id'];
    }

    /**
     * The row key of the person it belongs to: its instructor.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'event_id' => 'integer',
            'type' => InstructorEarningType::class,
            'amount' => 'integer',
            'corrects_earning_id' => 'integer',
            'made_by_person_id' => 'integer',
            'made_by_integration_key_id' => 'integer',
            'worked_out' => 'boolean',
            'terms_amount' => 'integer',
            'terms_percent' => 'integer',
            'terms_materials_fee_counts' => 'boolean',
            'meetings' => 'integer',
            'scheduled_seconds' => 'integer',
            'taught_seconds' => 'integer',
            'head_count' => 'integer',
            'fees_collected' => 'integer',
            'share_percent' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
