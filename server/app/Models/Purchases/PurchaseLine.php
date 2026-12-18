<?php

declare(strict_types=1);

namespace App\Models\Purchases;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\Person;
use App\Models\People\WritesMoments;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A line of a purchase as it was priced (docs/design.md PAY-2, INT-10): its type of line, what it is for
 * when it was priced, its words, its list price, its term, and each adjustment and tax as the price quote
 * made them, with the tax class it was priced in. The invoice completing the purchase raises is made from
 * these, never priced again. No line names a person.
 *
 * @property int $id
 * @property string $public_id
 * @property int $purchase_id
 * @property int $position From 0, in the order the lines are invoiced.
 * @property InvoiceLineType $type
 * @property string $for_reference The public id of what it was priced for: the session or the plan.
 * @property string $words What the line says.
 * @property int $list_amount Its list price, in minor units, in the purchase's currency.
 * @property ?string $starts_on The first day it pays for, `Y-m-d`; null for a line of no term.
 * @property ?string $ends_on The last day it pays for, `Y-m-d`; null for a line of no term.
 * @property ?string $tax_class_key The tax class it was priced in; null for none.
 * @property list<array{amount: int, reason: string, rule: string}> $adjustments What the price rules changed, in order.
 * @property list<array{name: string, rateMillionths: int, amount: int}> $taxes Its taxes, by name.
 * @property ?int $person_id The person the line is for, where that is not the buyer; null for the buyer.
 * @property bool $discountable Whether a discount may come off it when it is priced again.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('purchase_lines')]
#[Fillable(['purchase_id', 'position', 'type', 'for_reference', 'words', 'list_amount', 'starts_on', 'ends_on', 'tax_class_key', 'adjustments', 'taxes', 'person_id', 'discountable'])]
final class PurchaseLine extends Model implements AuditedRecord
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
            'purchase_id' => AuditClass::Ordinary,
            'position' => AuditClass::Ordinary,
            'type' => AuditClass::Ordinary,
            'for_reference' => AuditClass::Ordinary,
            'words' => AuditClass::Ordinary,
            'list_amount' => AuditClass::Ordinary,
            'starts_on' => AuditClass::Ordinary,
            'ends_on' => AuditClass::Ordinary,
            'tax_class_key' => AuditClass::Ordinary,
            'adjustments' => AuditClass::Ordinary,
            'taxes' => AuditClass::Ordinary,
            'person_id' => AuditClass::Ordinary,
            'discountable' => AuditClass::Ordinary,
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
            'purchase_id' => AuditReference::toRecord(Purchase::class),
            'person_id' => AuditReference::toRecord(Person::class),
        ];
    }

    /**
     * The trail names a line of a purchase through its purchase (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'purchase_id';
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
            'purchase_id' => 'integer',
            'position' => 'integer',
            'type' => InvoiceLineType::class,
            'list_amount' => 'integer',
            'adjustments' => 'array',
            'taxes' => 'array',
            'person_id' => 'integer',
            'discountable' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
