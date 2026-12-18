<?php

declare(strict_types=1);

namespace App\Models\ReadIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Integrations\PaymentTransactionType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Integrations\PluginRecord;
use App\Models\People\WritesMoments;
use App\Services\ReadIn\ProviderTransactions;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One charge or refund a payment plugin reported its payment company made, read in one by one
 * (docs/design.md PAY-14): the company's own id for it, whether it took money or gave it back, the charge a
 * refund gave back from where the company named one, what moved and when. It names nobody and holds
 * nothing of a payment method (P4). It is not a payment of the ledger: it pays no invoice and counts for
 * nobody's standing. Written once, by the reading job, through {@see ProviderTransactions}, and never changed.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The plugin that reported it.
 * @property string $provider_reference The payment company's own id for it.
 * @property PaymentTransactionType $type A charge, or a refund.
 * @property ?string $charge_provider_reference The company's id for the charge a refund gave back from; null for a charge, and for a refund that names none.
 * @property string $currency
 * @property int $amount What moved, in minor units, above nothing.
 * @property CarbonImmutable $happened_at When the company made it.
 * @property CarbonImmutable $created_at When it was read.
 * @property CarbonImmutable $updated_at
 */
#[Table('provider_transactions')]
#[Fillable(['plugin_id', 'provider_reference', 'type', 'charge_provider_reference', 'currency', 'amount', 'happened_at'])]
final class ProviderTransaction extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, since a transaction names nobody and holds no secret.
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
            'type' => AuditClass::Ordinary,
            'charge_provider_reference' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'happened_at' => AuditClass::Ordinary,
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
     * The payment company's reference names the transaction in every entry, where its public id does not.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['provider_reference'];
    }

    /**
     * The columns that name a person: none, since a transaction names nobody.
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
            'type' => PaymentTransactionType::class,
            'amount' => 'integer',
            'happened_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
