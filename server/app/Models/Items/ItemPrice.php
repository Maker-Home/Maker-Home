<?php

declare(strict_types=1);

namespace App\Models\Items;

use App\Contracts\AuditedRecord;
use App\Enums\AuditClass;
use App\Enums\Items\ItemPriceTerm;
use App\Enums\Memberships\PlanTerm;
use App\Models\Concerns\Audited;
use App\Models\Concerns\HasPublicId;
use App\Models\People\WritesMoments;
use App\Services\Items\Items;
use App\Support\Audit\AuditReference;
use App\Support\Memberships\Money;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;

/**
 * One price an item is offered at (docs/design.md D307, SVC-1, SVC-3, PAY-18): how it is paid, once, by
 * the month or by the year, and its amount, in minor units of the organization's currency and never below
 * nothing; or no amount, where the giver chooses it, which only a donation's price may have. An item may
 * have several prices on one term, at different amounts, and at most one with no amount; a price is its
 * term and its amount, and its amount is never changed in place. A price taken off is kept, as not
 * offered, since a recurring item or a paid line may name it, and is offered again by being set once more.
 * Written only through {@see Items}.
 *
 * @property int $id
 * @property string $public_id
 * @property int $item_id
 * @property ItemPriceTerm $term
 * @property ?int $price_amount The price of one term, in minor units; null where the giver chooses it.
 * @property string $price_currency The ISO 4217 code.
 * @property bool $offered Whether the item may be taken on it now.
 * @property CarbonImmutable $created_at
 * @property CarbonImmutable $updated_at
 */
#[Table('item_prices')]
#[Fillable(['item_id', 'term', 'price_amount', 'price_currency', 'offered'])]
final class ItemPrice extends Model implements AuditedRecord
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
            'item_id' => AuditClass::Ordinary,
            'term' => AuditClass::Ordinary,
            'price_amount' => AuditClass::Ordinary,
            'price_currency' => AuditClass::Ordinary,
            'offered' => AuditClass::Ordinary,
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
        return ['item_id' => AuditReference::toRecord(Item::class)];
    }

    /**
     * The trail names a term of an extra service through its extra service (AUD-7).
     */
    #[\Override]
    public static function auditParent(): string
    {
        return 'item_id';
    }

    /**
     * The price of one term; null where the giver chooses the amount.
     */
    public function price(): ?Money
    {
        return $this->price_amount === null ? null : new Money($this->price_amount, $this->price_currency);
    }

    /**
     * The length of one term of a price that recurs, which is every price a recurring item is billed on.
     *
     * @throws \LogicException When the price is paid once.
     */
    public function recurringTerm(): PlanTerm
    {
        return $this->term->recurs() ?? throw new \LogicException('A price paid once has no term that recurs.');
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
            'item_id' => 'integer',
            'term' => ItemPriceTerm::class,
            'price_amount' => 'integer',
            'offered' => 'boolean',
            'created_at' => 'immutable_datetime',
            'updated_at' => 'immutable_datetime',
        ];
    }
}
