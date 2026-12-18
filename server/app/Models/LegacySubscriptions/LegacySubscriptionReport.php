<?php

declare(strict_types=1);

namespace App\Models\LegacySubscriptions;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Integrations\SubscriptionReportType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\LegacySubscriptions\LegacySubscriptionReportTaker;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One report a payment company made of a subscription it runs itself, in the subscription's history
 * (docs/design.md PAY-56, INT-16): its plugin, the subscription's id at the company, what happened, the
 * payment, the company's status and the refund it names, the amount and interval it gives, and when it
 * happened by the company's own time. It is in the system's own terms, never the call's body. One report
 * is kept once, by its type, payment, status and refund, whatever is repeated. Kept as written; written
 * only through {@see LegacySubscriptionReportTaker}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The plugin whose call carried it.
 * @property string $subscription_reference The payment company's own id for the subscription.
 * @property SubscriptionReportType $type
 * @property ?string $payment_reference The payment company's own id for the payment it is about.
 * @property ?string $provider_status The payment company's own word for that payment's status.
 * @property ?string $refund_reference The payment company's own id for the refund it reports.
 * @property ?int $amount The amount it names, in minor units, as taken.
 * @property ?string $currency
 * @property ?int $interval_months The months the subscription charges for, where it says.
 * @property CarbonImmutable $reported_at When it happened, by the payment company's own time.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('legacy_subscription_reports')]
#[Fillable(['plugin_id', 'subscription_reference', 'type', 'payment_reference', 'provider_status', 'refund_reference', 'amount', 'currency', 'interval_months', 'reported_at'])]
final class LegacySubscriptionReport extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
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
            'plugin_id' => AuditClass::Ordinary,
            'subscription_reference' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'payment_reference' => AuditClass::Ordinary,
            'provider_status' => AuditClass::Ordinary,
            'refund_reference' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'interval_months' => AuditClass::Ordinary,
            'reported_at' => AuditClass::Ordinary,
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
     * The subscription's reference names the report in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['subscription_reference'];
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
            'plugin_id' => 'integer',
            'type' => SubscriptionReportType::class,
            'amount' => 'integer',
            'interval_months' => 'integer',
            'reported_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
