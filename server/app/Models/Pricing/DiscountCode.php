<?php

declare(strict_types=1);

namespace App\Models\Pricing;

use App\Contracts\AuditedRecord;
use App\Contracts\Referable;
use App\Enums\AuditClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\AffiliationType;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Pricing\DiscountCodes;
use App\Support\Audit\AuditReference;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A discount code (docs/design.md PAY-17, R187): the code a payer types, kept in capitals, its words, and
 * what it takes off a line of one type, or of any type but a donation: an amount in minor units of a
 * currency, or a share in millionths, never both. Its limits: one person or anyone, how many uses in all
 * and for one person, and the days it may be used on, both ends included; and the affiliation type it
 * is limited to, where it may also apply by itself, with no code typed (MEM-23). What it takes off never changes
 * once it is made; its limits and its end do, and it can be ended at once, after which it is never usable
 * again. How many times it is used is counted from its
 * {@see DiscountRedemption}s, never stored. Made and changed only through {@see DiscountCodes}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $code
 * @property string $words What it is, as the line's adjustment says it.
 * @property ?InvoiceLineType $line_type The type of line it applies to; null for any type but a donation.
 * @property ?int $amount_off What it takes off, in minor units; null where it takes a share.
 * @property ?string $amount_off_currency The ISO 4217 code of that amount.
 * @property ?int $share_off_millionths The share it takes off, in millionths: 250000 is a quarter.
 * @property ?int $for_person_id The one person who may use it; null for anyone.
 * @property ?int $uses_allowed How many uses it has in all; null for no limit.
 * @property ?int $uses_per_person How many uses one person has; null for no limit.
 * @property string $starts_on The first day it may be used, `Y-m-d`.
 * @property ?string $ends_on The last day it may be used, `Y-m-d`; null for no end.
 * @property ?CarbonImmutable $ended_at When it was ended at once; null for a code not ended.
 * @property ?int $affiliation_type_id The affiliation type it is limited to (MEM-23); null for anyone.
 * @property bool $applies_by_itself Whether it applies to people with its affiliation with no code typed: only with an affiliation type, and never with a number of uses.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('discount_codes')]
#[Fillable(['code', 'words', 'line_type', 'amount_off', 'amount_off_currency', 'share_off_millionths', 'for_person_id', 'uses_allowed', 'uses_per_person', 'starts_on', 'ends_on', 'ended_at', 'affiliation_type_id', 'applies_by_itself'])]
final class DiscountCode extends Model implements AuditedRecord, Referable
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. A code is given out to be typed, so it is no secret of a person's.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'code' => AuditClass::Ordinary,
            'words' => AuditClass::Ordinary,
            'line_type' => AuditClass::Ordinary,
            'amount_off' => AuditClass::Ordinary,
            'amount_off_currency' => AuditClass::Ordinary,
            'share_off_millionths' => AuditClass::Ordinary,
            'for_person_id' => AuditClass::Ordinary,
            'uses_allowed' => AuditClass::Ordinary,
            'uses_per_person' => AuditClass::Ordinary,
            'starts_on' => AuditClass::Ordinary,
            'ends_on' => AuditClass::Ordinary,
            'ended_at' => AuditClass::Ordinary,
            'affiliation_type_id' => AuditClass::Ordinary,
            'applies_by_itself' => AuditClass::Ordinary,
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
        return ['for_person_id' => AuditReference::toRecord(Person::class), 'affiliation_type_id' => AuditReference::toRecord(AffiliationType::class)];
    }

    /**
     * The code names the record in every entry of a change.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['code'];
    }

    /**
     * The amount it takes off; null where it takes a share.
     */
    public function amountOff(): ?Money
    {
        return $this->amount_off === null || $this->amount_off_currency === null ? null : new Money($this->amount_off, $this->amount_off_currency);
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
            'line_type' => InvoiceLineType::class,
            'amount_off' => 'integer',
            'share_off_millionths' => 'integer',
            'for_person_id' => 'integer',
            'uses_allowed' => 'integer',
            'uses_per_person' => 'integer',
            'ended_at' => 'immutable_datetime',
            'affiliation_type_id' => 'integer',
            'applies_by_itself' => 'boolean',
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
     * The name a reference gives it: its code.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->code;
    }
}
