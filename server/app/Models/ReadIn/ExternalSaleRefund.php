<?php

declare(strict_types=1);

namespace App\Models\ReadIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\ReadIn\ExternalSales;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What was given back of one {@see ExternalSale} since it was last read (docs/design.md PAY-61): the
 * amount, and the tax and the donation given back with it, in the sale's currency, and when it went back.
 * A sale given back in parts has a row for each part, so what was given back of it is the sum of its rows.
 * Written once, by the reading job, through {@see ExternalSales}, and never changed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $external_sale_id The sale it gave back of.
 * @property int $amount What was given back, in minor units, not below nothing.
 * @property ?int $tax The tax given back with it, in minor units; null where none was.
 * @property ?int $donation What of the donation was given back with it, in minor units; null where none was.
 * @property CarbonImmutable $refunded_at When it went back.
 * @property string $refunded_on Its day, `Y-m-d` in the organization's time zone.
 * @property CarbonImmutable $created_at When it was read.
 * @property CarbonImmutable $updated_at
 */
#[Table('external_sale_refunds')]
#[Fillable(['external_sale_id', 'amount', 'tax', 'donation', 'refunded_at', 'refunded_on'])]
final class ExternalSaleRefund extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'external_sale_id' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'tax' => AuditClass::Ordinary,
            'donation' => AuditClass::Ordinary,
            'refunded_at' => AuditClass::Ordinary,
            'refunded_on' => AuditClass::Ordinary,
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
        return [
            'external_sale_id' => AuditReference::toRecord(ExternalSale::class),
        ];
    }

    /**
     * The trail names a refund of an outside sale through its sale (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'external_sale_id';
    }

    /**
     * It names no person.
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return [];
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
            'external_sale_id' => 'integer',
            'amount' => 'integer',
            'tax' => 'integer',
            'donation' => 'integer',
            'refunded_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
