<?php

declare(strict_types=1);

namespace App\Models\Sessions;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Programs\Program;
use App\Services\Sessions\PricingLevels;
use App\Support\Audit\AuditReference;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Sessions\PricingLevelDetails;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One pricing level of a program, or a session's recorded copy of one (docs/design.md EVT-43, EVT-5, PAY-67): one of the ways
 * the session is registered for, at its position among its owner's. It has a name, a line of description, a
 * member's price, a nonmember's price and a materials fee, each null for none and zero for free, the most
 * registrations of it at one session, and the tax class its seat and its materials fee are each set apart in,
 * with on whose advice. A program's levels are every class's of it. It is retired, never deleted, since a
 * registration names it. Written only through {@see PricingLevels}, and its tax classes through the tax
 * table's writers of a program's and a session's lines.
 *
 * @property int $id
 * @property string $public_id
 * @property ?int $program_id The program it belongs to; null for a session's recorded copy.
 * @property ?int $session_id The session over or canceled whose recorded copy it is; null for a program's.
 * @property int $position Where it stands among its owner's, from 0.
 * @property ?string $name Its name; null where its owner has it alone and gave it none.
 * @property ?string $description A line of description; null for none.
 * @property ?int $member_price_amount A member's price, in minor units; null for none.
 * @property ?string $member_price_currency Its ISO 4217 code; null exactly where the amount is.
 * @property ?int $nonmember_price_amount A nonmember's price, in minor units; null for none.
 * @property ?string $nonmember_price_currency Its ISO 4217 code; null exactly where the amount is.
 * @property ?int $materials_fee_amount The materials fee, in minor units; null for none.
 * @property ?string $materials_fee_currency Its ISO 4217 code; null exactly where the amount is.
 * @property ?int $registration_limit The most registrations of it at one session; null for no such number.
 * @property ?CarbonImmutable $retired_at When it was retired; null while it is offered.
 * @property ?string $seat_tax_class_key The key of the tax class its seat is set apart in; null for the class of its type.
 * @property ?string $seat_tax_class_advised_by On whose advice its seat was set apart in that class; null where nobody's was given.
 * @property ?string $materials_fee_tax_class_key The key of the tax class its materials fee is set apart in; null for the class of its type.
 * @property ?string $materials_fee_tax_class_advised_by On whose advice its materials fee was set apart in that class; null where nobody's was given.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('pricing_levels')]
#[Fillable(['program_id', 'session_id', 'position', 'name', 'description', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'registration_limit', 'retired_at', 'seat_tax_class_key', 'seat_tax_class_advised_by', 'materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by'])]
final class PricingLevel extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: nothing of a level is a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        $classes = [];
        foreach (['public_id', 'program_id', 'session_id', 'position', 'name', 'description', 'member_price_amount', 'member_price_currency', 'nonmember_price_amount', 'nonmember_price_currency', 'materials_fee_amount', 'materials_fee_currency', 'registration_limit', 'retired_at', 'seat_tax_class_key', 'seat_tax_class_advised_by', 'materials_fee_tax_class_key', 'materials_fee_tax_class_advised_by', 'created_at', 'updated_at'] as $column) {
            $classes[$column] = AuditClass::Ordinary;
        }

        return $classes;
    }

    /**
     * What each reference column refers to: its program or its session.
     *
     * @return array<string, AuditReference>
     */
    #[\Override]
    public static function auditReferences(): array
    {
        return [
            'program_id' => AuditReference::toRecord(Program::class),
            'session_id' => AuditReference::toRecord(Session::class),
        ];
    }

    /**
     * A member's price, or null for none.
     */
    public function memberPrice(): ?Money
    {
        return self::money($this->member_price_amount, $this->member_price_currency);
    }

    /**
     * A nonmember's price, or null for none.
     */
    public function nonmemberPrice(): ?Money
    {
        return self::money($this->nonmember_price_amount, $this->nonmember_price_currency);
    }

    /**
     * The materials fee, or null for none.
     */
    public function materialsFee(): ?Money
    {
        return self::money($this->materials_fee_amount, $this->materials_fee_currency);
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
            'program_id' => 'integer',
            'session_id' => 'integer',
            'position' => 'integer',
            'member_price_amount' => 'integer',
            'nonmember_price_amount' => 'integer',
            'materials_fee_amount' => 'integer',
            'registration_limit' => 'integer',
            'retired_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }

    /**
     * An amount as two columns hold it: null for none.
     *
     * @param  ?int  $amount  The minor units.
     * @param  ?string  $currency  The ISO 4217 code.
     */
    private static function money(?int $amount, ?string $currency): ?Money
    {
        return $amount === null || $currency === null ? null : new Money($amount, $currency);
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
     * The name a reference gives it: its name, or the one a level is given where its owner has it alone and gave it none.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name ?? PricingLevelDetails::DEFAULT_NAME;
    }
}
