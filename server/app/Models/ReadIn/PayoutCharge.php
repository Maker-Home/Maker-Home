<?php

declare(strict_types=1);

namespace App\Models\ReadIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\ReadIn\Payouts;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One charge a payout carried, by the payment company's own id for it (docs/design.md PAY-14, PAY-51).
 * Which payment here it was is worked out when asked, and never kept. Written once, with its payout,
 * through {@see Payouts}, and never changed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payout_id The payout that carried it.
 * @property int $position Its place among the payout's charges, from 0, in the plugin's order.
 * @property string $company_reference The payment company's own id for the charge.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('payout_charges')]
#[Fillable(['payout_id', 'position', 'company_reference'])]
final class PayoutCharge extends Model implements AuditedRecord
{
    use Audited;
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
            'payout_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'company_reference' => AuditClass::Ordinary,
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
        return [
            'payout_id' => AuditReference::toRecord(Payout::class),
        ];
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
            'payout_id' => 'integer',
            'position' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
