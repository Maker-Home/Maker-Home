<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Contracts\Permissions\RecordOfPerson;
use App\Enums\AuditClass;
use App\Enums\Ledger\LedgerInvoiceKind;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Services\Ledger\Ledger;
use App\Support\Audit\AuditReference;
use App\Support\Ledger\PresentPayer;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A bill to one payer (docs/design.md PAY-5, PAY-19): where it came from, why, when it was raised and
 * is due, whether it blocks new registrations until paid, and who raised it by hand. Its lines say
 * what it is for; whether it is open, part paid, paid or void, and what is still owed on it, are
 * worked out from the ledger's rows when asked (P6). An invoice brought by an import announces nothing
 * and runs no handler (MIG-22). It is named to people by a short reference cut from its random id, so
 * nobody can count invoices (SEC-10). Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $payer_person_id Who it was raised for, as written; who pays it now is {@see presentPayerKey()}.
 * @property LedgerInvoiceKind $kind
 * @property ?string $origin_key What it was raised for, given by the code that raised it, so a second raise for the same thing answers this one; null where none was given.
 * @property ?string $reason Why, as an admin wrote it; null for one the system raised.
 * @property string $currency The ISO 4217 code every amount of it is in.
 * @property CarbonImmutable $raised_at
 * @property string $due_on The day it is due, `Y-m-d` in the organization's time zone.
 * @property bool $blocks_registrations Whether it blocks new registrations until paid (EVT-21).
 * @property ?int $raised_by_person_id The admin who raised it by hand; null for one the system raised.
 * @property bool $brought_by_import Whether an import brought it (MIG-22).
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('invoices')]
#[Fillable(['payer_person_id', 'kind', 'origin_key', 'reason', 'currency', 'raised_at', 'due_on', 'blocks_registrations', 'raised_by_person_id', 'brought_by_import'])]
final class Invoice extends Model implements AuditedRecord, RecordOfPerson
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class. Nothing of the ledger is secret or kept apart: amounts, days and words
     * are ordinary, and who a row belongs to is a reference.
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
            'origin_key' => AuditClass::Ordinary,
            'reason' => AuditClass::Ordinary,
            'currency' => AuditClass::Ordinary,
            'raised_at' => AuditClass::Ordinary,
            'due_on' => AuditClass::Ordinary,
            'blocks_registrations' => AuditClass::Ordinary,
            'raised_by_person_id' => AuditClass::Ordinary,
            'brought_by_import' => AuditClass::Ordinary,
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
            'raised_by_person_id' => AuditReference::toRecord(Person::class),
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
        return ['payer_person_id', 'raised_by_person_id'];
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
        $key = self::query()->whereKey($this->id)->selectRaw(PresentPayer::ofInvoice().' as present_payer')->value('present_payer');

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
            'kind' => LedgerInvoiceKind::class,
            'raised_at' => 'immutable_datetime',
            'blocks_registrations' => 'boolean',
            'raised_by_person_id' => 'integer',
            'brought_by_import' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
