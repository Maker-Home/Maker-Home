<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Sessions\PricingLevel;
use App\Services\Registrations\SessionPurchases;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * How many seats of one pricing level a purchase of seats holds (docs/design.md EVT-43, EVT-6): one row for
 * each level the purchase seats people at, written when it is opened, so the seats a level's open purchases
 * hold are counted when asked and never stored. A guest takes the level of the buyer who brings them.
 * Written only through {@see SessionPurchases}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $session_purchase_id
 * @property int $pricing_level_id
 * @property int $seats How many seats of the level, 1 or more.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('session_purchase_seats')]
#[Fillable(['session_purchase_id', 'pricing_level_id', 'seats'])]
final class SessionPurchaseSeat extends Model implements AuditedRecord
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
            'session_purchase_id' => AuditClass::Ordinary,
            'pricing_level_id' => AuditClass::Ordinary,
            'seats' => AuditClass::Ordinary,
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
            'session_purchase_id' => AuditReference::toRecord(SessionPurchase::class),
            'pricing_level_id' => AuditReference::toRecord(PricingLevel::class),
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
            'session_purchase_id' => 'integer',
            'pricing_level_id' => 'integer',
            'seats' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
