<?php

declare(strict_types=1);

namespace App\Models\ReadIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\ReadIn\Payouts;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One payout a payment plugin reported as paid out (docs/design.md PAY-14, PAY-51): the company's own id
 * for it, when it was paid out, and its amounts as the plugin reported them. What it paid out is what the
 * charges it carried came to, less what it took back of earlier ones and the company's fees, with any
 * other adjustment, so it can be below nothing. The charges it carried are its {@see PayoutItem} rows.
 * Written once, by the reading job, through {@see Payouts}, and never changed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The plugin that reported it.
 * @property string $provider_reference The payment company's own id for it.
 * @property CarbonImmutable $paid_out_at When it was paid out.
 * @property string $currency
 * @property int $gross What the charges it carried came to, in minor units, not below nothing.
 * @property int $returned What it took back of earlier charges, in minor units, not below nothing.
 * @property int $fees What the company kept, in minor units, not below nothing.
 * @property int $adjustments Any other change the company made to it, in minor units, above or below nothing.
 * @property int $net What it paid out, in minor units; below nothing where it took back more than it carried.
 * @property CarbonImmutable $created_at When it was read.
 * @property CarbonImmutable $updated_at
 */
#[Table('payouts')]
#[Fillable(['plugin_id', 'provider_reference', 'paid_out_at', 'currency', 'gross', 'returned', 'fees', 'adjustments', 'net'])]
final class Payout extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, since a payout names nobody and holds no secret.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'plugin_id' => AuditClass::Ordinary,
            'provider_reference' => AuditClass::Ordinary,
            'paid_out_at' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'gross' => AuditClass::Ordinary,
            'returned' => AuditClass::Ordinary,
            'fees' => AuditClass::Ordinary,
            'adjustments' => AuditClass::Ordinary,
            'net' => AuditClass::Ordinary,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
        ];
    }

    /**
     * The payment company's reference names the payout in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['provider_reference'];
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
            'plugin_id' => 'integer',
            'paid_out_at' => 'immutable_datetime',
            'gross' => 'integer',
            'returned' => 'integer',
            'fees' => 'integer',
            'adjustments' => 'integer',
            'net' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
