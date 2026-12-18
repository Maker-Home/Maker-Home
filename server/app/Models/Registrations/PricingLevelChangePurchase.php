<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Purchases\Purchase;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Registrations\PricingLevelChanges;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The change of a registration to a dearer pricing level that a purchase pays the difference for
 * (docs/design.md EVT-44): one row for each such purchase, written when it is opened, so the seat of the new
 * level the open purchase holds is counted when asked and never stored, and the purchase, once paid, knows
 * which registration takes which level. Written only through {@see PricingLevelChanges}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $purchase_id
 * @property int $registration_id
 * @property int $session_id
 * @property int $from_pricing_level_id The level the registration held when the purchase was opened.
 * @property int $to_pricing_level_id The level it takes once the purchase is paid.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('pricing_level_change_purchases')]
#[Fillable(['purchase_id', 'registration_id', 'session_id', 'from_pricing_level_id', 'to_pricing_level_id'])]
final class PricingLevelChangePurchase extends Model implements AuditedRecord
{
    use Audited;
    use HasPublicId;
    use WritesMoments;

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
            'purchase_id' => AuditClass::Ordinary,
            'registration_id' => AuditClass::Ordinary,
            'session_id' => AuditClass::Ordinary,
            'from_pricing_level_id' => AuditClass::Ordinary,
            'to_pricing_level_id' => AuditClass::Ordinary,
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
            'purchase_id' => AuditReference::toRecord(Purchase::class),
            'registration_id' => AuditReference::toRecord(Registration::class),
            'session_id' => AuditReference::toRecord(Session::class),
            'from_pricing_level_id' => AuditReference::toRecord(PricingLevel::class),
            'to_pricing_level_id' => AuditReference::toRecord(PricingLevel::class),
        ];
    }

    /**
     * The trail names a purchase of a change of pricing level through its registration (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'registration_id';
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
            'purchase_id' => 'integer',
            'registration_id' => 'integer',
            'session_id' => 'integer',
            'from_pricing_level_id' => 'integer',
            'to_pricing_level_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
