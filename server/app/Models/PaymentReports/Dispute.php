<?php

declare(strict_types=1);

namespace App\Models\PaymentReports;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Integrations\PluginRecord;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\PaymentReports\Disputes;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A payer's dispute of a charge with their bank, as its payment company reported it (docs/design.md
 * PAY-11): the plugin, the company's own id for the dispute and the charge it is about. Where it stands
 * is its newest {@see DisputeEvent} by the company's own time, and what admins wrote of it is its
 * {@see DisputeNote} rows; nothing is done to the member. Its payer is its charge's. Kept as written;
 * written only through {@see Disputes}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $plugin_id The plugin whose company reported it.
 * @property string $provider_reference The payment company's own id for the dispute.
 * @property int $charge_id The charge it disputes.
 * @property int $person_id The payer who disputed: its charge's, moved with it by a merge.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('disputes')]
#[Fillable(['plugin_id', 'provider_reference', 'charge_id', 'person_id'])]
final class Dispute extends Model implements AuditedRecord, RecordOfPerson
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
            'provider_reference' => AuditClass::Ordinary,
            'charge_id' => AuditClass::Ordinary,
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
            'charge_id' => AuditReference::toRecord(Charge::class),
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
     * The row key of the person it belongs to: its payer.
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->person_id;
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
            'charge_id' => 'integer',
            'person_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
