<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\Concerns\KeptAsWritten;
use App\Models\People\WritesMoments;
use App\Services\Ledger\Ledger;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * What a refund took back of one credit its payment left (docs/design.md PAY-10, PAY-41): what it paid
 * beyond what was owed, what a void gave back of it, or the whole of a payment that could not be applied.
 * What it took is no longer the payer's to spend. Written only through {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $refund_id
 * @property int $credit_id
 * @property int $amount In minor units, above nothing.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('refund_credits')]
#[Fillable(['refund_id', 'credit_id', 'amount'])]
final class RefundCredit extends Model implements AuditedRecord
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
            'refund_id' => AuditClass::Ordinary,
            'credit_id' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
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
            'refund_id' => AuditReference::toRecord(Refund::class),
            'credit_id' => AuditReference::toRecord(Credit::class),
        ];
    }

    /**
     * The trail names credit a refund gave through its refund (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'refund_id';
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
            'refund_id' => 'integer',
            'credit_id' => 'integer',
            'amount' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
