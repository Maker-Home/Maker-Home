<?php

declare(strict_types=1);

namespace App\Models\Ledger;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Ledger\InvoiceLineType;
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
 * One line of an invoice (docs/design.md PAY-5, PAY-42, PAY-70): its type, the public id of what it is
 * for, its words, its price before tax after its price changes, the days it pays for, and the tax class
 * it was set apart in where it was (PAY-67). A line below
 * nothing gives back, and is spent on the invoice's other lines as it is raised; one that gives back part of a
 * line already charged names that line, which then stands at that much less. Its price changes are
 * {@see InvoiceLinePriceChange} rows and its taxes {@see InvoiceLineTax} rows. Written only through
 * {@see Ledger}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $invoice_id
 * @property int $position Its place on the invoice, from 0.
 * @property InvoiceLineType $type
 * @property string $for_record The public id of what it is for: the membership, the holding, the donation, or the payer for a fee raised by hand.
 * @property string $words What it says, for the payer.
 * @property int $amount Its price before tax, in minor units: below nothing for a line that gives back.
 * @property ?string $term_starts_on The first day it pays for, `Y-m-d`; null for a line that pays for no days.
 * @property ?string $term_ends_on The last day it pays for, `Y-m-d`.
 * @property ?string $tax_class_key The key of the tax class the line was priced in, its own or its type's, as the price quote answered it; null for a line in no class. What it was charged is its tax rows.
 * @property ?int $gives_back_of_line_id The line already charged that this line gives back part of, as the credit line of a change of plan gives back the unused days of the term's line; null for any other line. Written when it is raised and never changed.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('invoice_lines')]
#[Fillable(['invoice_id', 'position', 'type', 'for_record', 'words', 'amount', 'term_starts_on', 'term_ends_on', 'tax_class_key', 'gives_back_of_line_id'])]
final class InvoiceLine extends Model implements AuditedRecord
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
            'invoice_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'for_record' => AuditClass::Ordinary,
            'words' => AuditClass::Ordinary,
            'amount' => AuditClass::Ordinary,
            'term_starts_on' => AuditClass::Ordinary,
            'term_ends_on' => AuditClass::Ordinary,
            'tax_class_key' => AuditClass::Ordinary,
            'gives_back_of_line_id' => AuditClass::Ordinary,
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
            'invoice_id' => AuditReference::toRecord(Invoice::class),
            'gives_back_of_line_id' => AuditReference::toRecord(self::class),
        ];
    }

    /**
     * The trail names a line through its invoice (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'invoice_id';
    }

    /**
     * A line's words name it beside its invoice, so a line that is gone still reads (AUD-7).
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['words'];
    }

    /**
     * The columns that name a person, which a merge moves (MEM-14).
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
            'invoice_id' => 'integer',
            'position' => 'integer',
            'type' => InvoiceLineType::class,
            'amount' => 'integer',
            'gives_back_of_line_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
