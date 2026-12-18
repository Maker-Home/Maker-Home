<?php

declare(strict_types=1);

namespace App\Models\Registrations;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Ledger\Invoice;
use App\Models\Payments\Charge;
use App\Models\People\WritesMoments;
use App\Models\Sessions\PricingLevel;
use App\Models\Sessions\Session;
use App\Services\Registrations\PricingLevelChanges;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The change of a registration to a dearer pricing level paid with the payer's saved method
 * (docs/design.md EVT-44): one row for each such change, written with the invoice of the difference, so
 * the seat of the new level it holds while its charge is not settled is counted when asked and never
 * stored, and the invoice, once paid, knows which registration takes which level. Written only through
 * {@see PricingLevelChanges}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $registration_id
 * @property int $session_id
 * @property int $from_pricing_level_id The level the registration held when the change was asked.
 * @property int $to_pricing_level_id The level it takes once the invoice is paid.
 * @property int $invoice_id The invoice of the difference.
 * @property ?int $charge_id The charge of the saved method; null where the payer's credit paid the invoice whole.
 * @property bool $by_staff Whether an admin or an instructor asked the change, so the person is told.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('pricing_level_change_charges')]
#[Fillable(['registration_id', 'session_id', 'from_pricing_level_id', 'to_pricing_level_id', 'invoice_id', 'charge_id', 'by_staff'])]
final class PricingLevelChangeCharge extends Model implements AuditedRecord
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
            'registration_id' => AuditClass::Ordinary,
            'session_id' => AuditClass::Ordinary,
            'from_pricing_level_id' => AuditClass::Ordinary,
            'to_pricing_level_id' => AuditClass::Ordinary,
            'invoice_id' => AuditClass::Ordinary,
            'charge_id' => AuditClass::Ordinary,
            'by_staff' => AuditClass::Ordinary,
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
            'registration_id' => AuditReference::toRecord(Registration::class),
            'session_id' => AuditReference::toRecord(Session::class),
            'from_pricing_level_id' => AuditReference::toRecord(PricingLevel::class),
            'to_pricing_level_id' => AuditReference::toRecord(PricingLevel::class),
            'invoice_id' => AuditReference::toRecord(Invoice::class),
            'charge_id' => AuditReference::toRecord(Charge::class),
        ];
    }

    /**
     * The trail names a charge for a change of pricing level through its registration (AUD-7).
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
            'registration_id' => 'integer',
            'session_id' => 'integer',
            'from_pricing_level_id' => 'integer',
            'to_pricing_level_id' => 'integer',
            'invoice_id' => 'integer',
            'charge_id' => 'integer',
            'by_staff' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
