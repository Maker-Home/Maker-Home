<?php

declare(strict_types=1);

namespace App\Models\Recovery;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Recovery\RecoveryCause;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Recovery\RecoveryCaseService;
use App\Support\Audit\AuditReference;
use App\Support\Ledger\PresentPayer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A case of a failed payment (docs/design.md PAY-21, PAY-22, PAY-34, D106): one thing whose lines were
 * not paid, its payer, why, the charge that failed, and the day it was opened, from which its retries and
 * its steps are counted. The lines it is about are its {@see RecoveryCaseLine} rows. It is a record of its
 * payer, so a link's token issued for it sees what the payer sees of their own (SEC-32). Where it stands is
 * never stored: it is worked out from its lines, the charges that pay them, a hold and a closing. A row is
 * kept as it was written; a merge alone moves its payer. Written only through {@see RecoveryCaseService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payer_person_id Who paid for the thing when it was opened, as written; who pays now is {@see presentPayerKey()}.
 * @property InvoiceLineKind $kind The kind of the thing's lines.
 * @property string $for_record The public id of the thing: the membership, the holding, the donation.
 * @property RecoveryCause $cause Why its lines were not paid, which picks the response.
 * @property ?int $failed_charge_id The charge that failed; null where the payer had no saved method.
 * @property CarbonImmutable $opened_at
 * @property string $opened_on The day it was opened, `Y-m-d` in the organization's time zone.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('recovery_cases')]
#[Fillable(['payer_person_id', 'kind', 'for_record', 'cause', 'failed_charge_id', 'opened_at', 'opened_on'])]
final class RecoveryCase extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: what it is for, why and when are ordinary, and who it belongs to is a
     * reference.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'payer_person_id' => AuditClass::Ordinary,
            'kind' => AuditClass::Ordinary,
            'for_record' => AuditClass::Ordinary,
            'cause' => AuditClass::Ordinary,
            'failed_charge_id' => AuditClass::Ordinary,
            'opened_at' => AuditClass::Ordinary,
            'opened_on' => AuditClass::Ordinary,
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
            'payer_person_id' => AuditReference::toRecord(Person::class),
            'failed_charge_id' => AuditReference::toRecord(Charge::class),
        ];
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
     *
     * @return list<string>
     */
    #[\Override]
    public static function personColumns(): array
    {
        return ['payer_person_id'];
    }

    /**
     * The row key of the person it belongs to now, whose relationship to the caller the permission
     * function reads (PRM-15): who pays it now ({@see presentPayerKey()}).
     */
    #[\Override]
    public function personKey(): int
    {
        return $this->presentPayerKey();
    }

    /**
     * The row key of who pays it now, by the one rule of {@see PresentPayer}: a household's present
     * payer for one of a household's membership, the payer it was raised for otherwise. The payer written
     * on the row is never rewritten (R207, D218).
     */
    public function presentPayerKey(): int
    {
        $key = self::query()->whereKey($this->id)->selectRaw(PresentPayer::ofCase().' as present_payer')->value('present_payer');

        return is_numeric($key) ? (int) $key : $this->payer_person_id;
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
            'payer_person_id' => 'integer',
            'kind' => InvoiceLineKind::class,
            'cause' => RecoveryCause::class,
            'failed_charge_id' => 'integer',
            'opened_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
