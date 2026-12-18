<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Models\Purchases\Purchase;
use App\Support\Audit\AuditReference;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * A purchase of an item with a card entered (docs/design.md POR-20, PAY-18): the purchase, the price it is
 * bought at and the amount the giver chose where the price has none, written once when the purchase is
 * opened. What the person typed is the purchase's own working state, never here.
 *
 * @property int $id
 * @property string $public_id
 * @property int $purchase_id
 * @property int $item_price_id
 * @property ?int $amount The amount the giver chose for each term, in minor units, where the price has none; null otherwise.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('item_purchases')]
#[Fillable(['purchase_id', 'item_price_id', 'amount'])]
final class ItemPurchase extends Model implements AuditedRecord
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
            'item_price_id' => AuditClass::Ordinary,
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
            'purchase_id' => AuditReference::toRecord(Purchase::class),
            'item_price_id' => AuditReference::toRecord(ItemPrice::class),
        ];
    }

    /**
     * The trail names an extra service bought through its purchase (AUD-7).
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
            'item_price_id' => 'integer',
            'amount' => 'integer',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
