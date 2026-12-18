<?php

declare(strict_types=1);

namespace App\Models\Pricing;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Pricing\TaxTable;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * The tax class a type of invoice line is in (docs/design.md PAY-65, PAY-66): one row a type at most. A
 * type with no row, or a row that names no class, is in no class and is not taxed, so every type starts
 * untaxed and is taxed only because the treasurer put it in a taxed class, on whose advice the row keeps.
 * Written only through {@see TaxTable}.
 *
 * @property int $id
 * @property string $public_id
 * @property InvoiceLineType $line_type
 * @property ?int $tax_class_id The class; null for none.
 * @property ?string $advised_by On whose advice the type was put in its class: always given for a taxed
 *                               class; null where nobody's was given.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('line_type_tax_classes')]
#[Fillable(['line_type', 'tax_class_id', 'advised_by'])]
final class LineTypeTaxClass extends Model implements AuditedRecord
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
            'line_type' => AuditClass::Ordinary,
            'tax_class_id' => AuditClass::Ordinary,
            'advised_by' => AuditClass::Ordinary,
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
        return ['tax_class_id' => AuditReference::toRecord(TaxClass::class)];
    }

    /**
     * The trail names a charge type's tax class through its tax class (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'tax_class_id';
    }

    /**
     * The type names the row in every entry of a change.
     *
     * @return list<string>
     */
    #[\Override]
    public static function auditNamingFields(): array
    {
        return ['line_type'];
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
            'line_type' => InvoiceLineType::class,
            'tax_class_id' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
