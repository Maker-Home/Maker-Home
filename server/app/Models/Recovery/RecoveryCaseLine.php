<?php

declare(strict_types=1);

namespace App\Models\Recovery;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\WritesMoments;
use App\Services\Recovery\RecoveryCaseService;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One line of the ledger a case of a failed payment is about (docs/design.md PAY-22, PAY-34): the case is
 * recovered once every one of its lines is paid, and its invoices and charges are under it for a link's
 * token (SEC-32). A later term of the same thing that fails while the case is open is added to it. Kept as
 * it was written. Written only through {@see RecoveryCaseService}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $recovery_case_id
 * @property int $invoice_line_id
 * @property CarbonImmutable $added_at
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('recovery_case_lines')]
#[Fillable(['recovery_case_id', 'invoice_line_id', 'added_at'])]
final class RecoveryCaseLine extends Model implements AuditedRecord
{
    use Audited, KeptAsWritten {
        KeptAsWritten::performUpdate insteadof Audited;
        KeptAsWritten::performDeleteOnModel insteadof Audited;
    }
    use HasPublicId;
    use WritesMoments;

    /**
     * Each column's audit class: all ordinary.
     *
     * @return array<string, AuditClass>
     */
    #[\Override]
    public static function auditClasses(): array
    {
        return [
            'public_id' => AuditClass::Ordinary,
            'recovery_case_id' => AuditClass::Ordinary,
            'invoice_line_id' => AuditClass::Ordinary,
            'added_at' => AuditClass::Ordinary,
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
            'recovery_case_id' => AuditReference::toRecord(RecoveryCase::class),
            'invoice_line_id' => AuditReference::toRecord(InvoiceLine::class),
        ];
    }

    /**
     * The trail names a line of a recovery case through its case (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'recovery_case_id';
    }

    /**
     * No column names a person.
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
            'recovery_case_id' => 'integer',
            'invoice_line_id' => 'integer',
            'added_at' => 'immutable_datetime',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
