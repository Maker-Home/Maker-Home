<?php

declare(strict_types=1);

namespace App\Models\Pricing;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Ledger\InvoiceLineKind;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Pricing\DiscountCodes;
use App\Support\Audit\AuditReference;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A discount code (docs/design.md PAY-17, R187): the code a payer types, kept in capitals, its words, and
 * what it takes off a line of one kind, or of any kind but a donation: an amount in minor units of a
 * currency, or a share in millionths, never both. Its limits: one person or anyone, how many uses in all
 * and for one person, and the days it may be used on, both ends included. What it takes off never changes
 * once it is made; its limits and its end do, and it can be ended at once, after which it is never usable
 * again. How many times it is used is counted from its
 * {@see DiscountRedemption}s, never stored. Made and changed only through {@see DiscountCodes}.
 *
 * @property int $id
 * @property string $public_id
 * @property string $code
 * @property string $words What it is, as the line's adjustment says it.
 * @property ?InvoiceLineKind $line_kind The kind of line it applies to; null for any kind but a donation.
 * @property ?int $amount_off What it takes off, in minor units; null where it takes a share.
 * @property ?string $amount_off_currency The ISO 4217 code of that amount.
 * @property ?int $share_off_millionths The share it takes off, in millionths: 250000 is a quarter.
 * @property ?int $for_person_id The one person who may use it; null for anyone.
 * @property ?int $uses_allowed How many uses it has in all; null for no limit.
 * @property ?int $uses_per_person How many uses one person has; null for no limit.
 * @property string $starts_on The first day it may be used, `Y-m-d`.
 * @property ?string $ends_on The last day it may be used, `Y-m-d`; null for no end.
 * @property ?CarbonImmutable $ended_at When it was ended at once; null for a code not ended.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('discount_codes')]
#[Fillable(['code', 'words', 'line_kind', 'amount_off', 'amount_off_currency', 'share_off_millionths', 'for_person_id', 'uses_allowed', 'uses_per_person', 'starts_on', 'ends_on', 'ended_at'])]
final class DiscountCode extends Model implements AuditedRecord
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
            'line_kind' => AuditClass::Ordinary,
            'amount_off' => AuditClass::Ordinary,
            'amount_off_currency' => AuditClass::Ordinary,
            'share_off_millionths' => AuditClass::Ordinary,
            'for_person_id' => AuditClass::Ordinary,
            'uses_allowed' => AuditClass::Ordinary,
            'uses_per_person' => AuditClass::Ordinary,
            'starts_on' => AuditClass::Ordinary,
            'ends_on' => AuditClass::Ordinary,
            'ended_at' => AuditClass::Ordinary,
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
        return ['for_person_id' => AuditReference::toRecord(Person::class)];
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
            'line_kind' => InvoiceLineKind::class,
            'amount_off' => 'integer',
            'share_off_millionths' => 'integer',
            'for_person_id' => 'integer',
            'uses_allowed' => 'integer',
            'uses_per_person' => 'integer',
            'ended_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
