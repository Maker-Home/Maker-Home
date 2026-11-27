<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Support\Memberships\Money;

/**
 * One pricing level as a course or a general event is given it whole (docs/design.md EVT-43): its id where
 * it keeps a level the record has, or none for a new one, its name, its description, its three prices and
 * the most registrations of it at one event. A copy of a level, as a repeat makes, also carries the tax
 * class each of its lines is set apart in; a level sent through the API carries none, and one it keeps by
 * its id keeps its own.
 */
final readonly class PricingLevelInput
{
    /**
     * @param  ?string  $id  The public id of the level it keeps; null for a new one.
     * @param  ?string  $name  Its name; null for none, which only a record's one level may have.
     * @param  ?string  $description  A line of description; null for none.
     * @param  ?Money  $memberPrice  A member's price; null for none.
     * @param  ?Money  $nonmemberPrice  A nonmember's price; null for none.
     * @param  ?Money  $materialsFee  The materials fee; null for none.
     * @param  ?int  $limit  The most registrations of it at one event; null for no such number.
     * @param  ?string  $seatTaxClassKey  A copy's class for its seat; null for the class of its type.
     * @param  ?string  $seatTaxClassAdvisedBy  On whose advice; null for none.
     * @param  ?string  $materialsFeeTaxClassKey  A copy's class for its materials fee; null for the class of its type.
     * @param  ?string  $materialsFeeTaxClassAdvisedBy  On whose advice; null for none.
     */
    public function __construct(
        public ?string $id,
        public ?string $name,
        public ?string $description,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $limit,
        public ?string $seatTaxClassKey = null,
        public ?string $seatTaxClassAdvisedBy = null,
        public ?string $materialsFeeTaxClassKey = null,
        public ?string $materialsFeeTaxClassAdvisedBy = null,
    ) {}

    /**
     * One level with nothing stated, which a record given no levels starts with.
     */
    public static function blank(): self
    {
        return new self(null, null, null, null, null, null, null);
    }

    /**
     * The same level at other prices, as the rule of how a person comes and who it is for leaves them.
     *
     * @param  ?Money  $member  A member's price; null for none.
     * @param  ?Money  $nonmember  A nonmember's price; null for none.
     * @param  ?Money  $materials  The materials fee; null for none.
     */
    public function withPrices(?Money $member, ?Money $nonmember, ?Money $materials): self
    {
        return new self($this->id, $this->name, $this->description, $member, $nonmember, $materials, $this->limit,
            $this->seatTaxClassKey, $this->seatTaxClassAdvisedBy, $this->materialsFeeTaxClassKey, $this->materialsFeeTaxClassAdvisedBy);
    }

    /**
     * Whether two levels state the same: id, name, description, prices and number.
     *
     * @param  self  $other  The other.
     */
    public function sameAs(self $other): bool
    {
        $sameMoney = static fn (?Money $a, ?Money $b): bool => $a?->amount === $b?->amount && $a?->currency === $b?->currency;

        return $this->id === $other->id && $this->name === $other->name && $this->description === $other->description
            && $sameMoney($this->memberPrice, $other->memberPrice) && $sameMoney($this->nonmemberPrice, $other->nonmemberPrice)
            && $sameMoney($this->materialsFee, $other->materialsFee) && $this->limit === $other->limit;
    }

    /**
     * Whether two lists of levels state the same, in the same order.
     *
     * @param  list<self>  $a  One list.
     * @param  list<self>  $b  The other.
     */
    public static function sameLists(array $a, array $b): bool
    {
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $place => $level) {
            if (! $level->sameAs($b[$place])) {
                return false;
            }
        }

        return true;
    }
}
