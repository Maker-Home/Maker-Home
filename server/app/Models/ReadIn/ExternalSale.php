<?php

declare(strict_types=1);

namespace App\Models\ReadIn;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\ReadIn\ExternalSaleChannel;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\ReadIn\ExternalSales;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One sale a payment plugin reported as taken at its payment company outside this system, such as at its
 * own register (docs/design.md PAY-61, PAY-18): the company's own id for it, when and where it was taken,
 * its amount, tax and donation as the plugin reported them when it was first read, and the member it
 * belongs to where exactly one matched the company's customer, and where it was taken, at the company's
 * register or on one of its own invoices (PAY-64), as the plugin reported it. What was given back of it later is its
 * {@see ExternalSaleRefund} rows. It is not a payment of the ledger: it pays no invoice and counts for
 * nobody's standing (PAY-63). Written once, by the reading job, through {@see ExternalSales}, and never
 * changed but by a merge moving its person (MEM-14).
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The plugin that reported it.
 * @property string $provider_reference The payment company's own id for it.
 * @property CarbonImmutable $sold_at When it was taken.
 * @property string $sold_on Its day, `Y-m-d` in the organization's time zone.
 * @property string $currency
 * @property int $amount What was taken, in minor units.
 * @property ?int $tax The tax the company collected, in minor units; null where it reported none.
 * @property ?int $donation What of it was a donation, in minor units; null where none was.
 * @property ?string $location The company's name for where it was taken.
 * @property ExternalSaleChannel $channel Where it was taken: at a register or on an invoice of the company's.
 * @property ?int $person_id The member it belongs to; null for nobody.
 * @property CarbonImmutable $created_at When it was read.
 * @property CarbonImmutable $updated_at
 */
#[Table('external_sales')]
#[Fillable(['plugin_id', 'provider_reference', 'sold_at', 'sold_on', 'currency', 'amount', 'tax', 'donation', 'location', 'channel', 'person_id'])]
final class ExternalSale extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary, as a payment of the ledger's are, and who it belongs to is a
     * reference.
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
            'sold_at' => AuditClass::Ordinary,
            'sold_on' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'tax' => AuditClass::Ordinary,
            'donation' => AuditClass::Ordinary,
            'location' => AuditClass::Ordinary,
            'channel' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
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
            'plugin_id' => AuditReference::toRecord(PluginRecord::class),
            'person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The column that names a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['person_id'];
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
            'sold_at' => 'immutable_datetime',
            'amount' => 'integer',
            'tax' => 'integer',
            'donation' => 'integer',
            'channel' => ExternalSaleChannel::class,
            'person_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
