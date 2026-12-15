<?php

declare(strict_types=1);

namespace App\Models\Memberships;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Memberships\PlanTerm;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Programs\Program;
use App\Services\Memberships\PlanService;
use App\Support\Audit\AuditReference;
use App\Support\Memberships\GracePeriods;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A type of membership (docs/design.md MEM-3, MEM-17): its name, its price for one term in minor
 * units of a currency, never below nothing, its term, how many people it covers, its grace period with
 * the day it began to apply, whether a membership on it needs an admin's approval before it starts,
 * whether the public can buy it, a description in plain text, which may be none, and the program a new
 * member's first term starts after, which may be none (MEM-24). Each grace period it had
 * before is a {@see PlanGracePeriod}. A plan's name is data, never code. What a plan grants in another
 * part is added with that part. Made and changed only through {@see PlanService}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $name
 * @property int $price_amount The price for one term, in minor units.
 * @property string $price_currency The ISO 4217 code.
 * @property PlanTerm $term
 * @property int $people_covered How many people one membership on it covers; more than one is a family plan.
 * @property int $grace_period_seconds How long past the last paid day a membership is in grace, now.
 * @property string $grace_applies_from The day the grace it has now began to apply, `Y-m-d`.
 * @property bool $needs_approval
 * @property bool $public_can_buy
 * @property ?string $description What it is and who it is for, as plain text; null for none.
 * @property ?int $first_term_program_id The program a new member's first term starts after, which they complete first (MEM-24); null for none.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('plans')]
#[Fillable(['name', 'price_amount', 'price_currency', 'term', 'people_covered', 'grace_period_seconds', 'grace_applies_from', 'needs_approval', 'public_can_buy', 'description', 'first_term_program_id'])]
final class Plan extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /** The length of the day the grace period is counted in. */
    public const int SECONDS_A_DAY = 86400;

    /**
     * Each column's audit class.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'name' => AuditClass::Ordinary,
            'price_amount' => AuditClass::Ordinary,
            'price_currency' => AuditClass::Ordinary,
            'term' => AuditClass::Ordinary,
            'people_covered' => AuditClass::Ordinary,
            'grace_period_seconds' => AuditClass::Ordinary,
            'grace_applies_from' => AuditClass::Ordinary,
            'needs_approval' => AuditClass::Ordinary,
            'public_can_buy' => AuditClass::Ordinary,
            'description' => AuditClass::Ordinary,
            'first_term_program_id' => AuditClass::Ordinary,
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
        return ['first_term_program_id' => AuditReference::toRecord(Program::class)];
    }

    /**
     * The price for one term.
     */
    public function price(): Money
    {
        return new Money($this->price_amount, $this->price_currency);
    }

    /**
     * The grace period in whole days, a part of a day counting as a day: a membership is in grace on
     * each day that begins before the period ends.
     */
    public function graceDays(): int
    {
        return GracePeriods::daysOf($this->grace_period_seconds);
    }

    /**
     * Whether one membership on it covers a household, not one person alone.
     */
    public function isFamilyPlan(): bool
    {
        return $this->people_covered > 1;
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
            'price_amount' => 'integer',
            'term' => PlanTerm::class,
            'people_covered' => 'integer',
            'grace_period_seconds' => 'integer',
            'needs_approval' => 'boolean',
            'public_can_buy' => 'boolean',
            'first_term_program_id' => 'integer',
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
