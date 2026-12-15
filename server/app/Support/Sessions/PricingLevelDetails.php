<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Contracts\Referable;
use App\Enums\Sessions\SessionPriceFor;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * One pricing level of a program, or a session's recorded copy of one, as the events part reads it (docs/design.md EVT-43,
 * EVT-5, PAY-67): its name, its description, its three prices, the most registrations of it at one session,
 * whether it is retired, and the tax class each of its two lines is set apart in. A price left out is null,
 * and null is not zero.
 */
final readonly class PricingLevelDetails implements Referable
{
    /** The name a level is given where its session has it alone and gave it none. */
    public const string DEFAULT_NAME = 'Standard';

    /**
     * @param  int  $key  Its row key, which never leaves the server.
     * @param  string  $id  Its public id.
     * @param  int  $position  Where it stands among its owner's, from 0.
     * @param  ?string  $name  Its name; null where its owner has it alone and gave it none.
     * @param  ?string  $description  A line of description; null for none.
     * @param  ?Money  $memberPrice  A member's price; null for none.
     * @param  ?Money  $nonmemberPrice  A nonmember's price; null for none.
     * @param  ?Money  $materialsFee  The materials fee; null for none.
     * @param  ?int  $limit  The most registrations of it at one session; null for no such number.
     * @param  bool  $retired  Whether it is retired, offered to nobody new.
     * @param  ?string  $seatTaxClassKey  The tax class its seat is set apart in; null for the class of its type.
     * @param  ?string  $seatTaxClassAdvisedBy  On whose advice; null where nobody's was given.
     * @param  ?string  $materialsFeeTaxClassKey  The tax class its materials fee is set apart in; null for the class of its type.
     * @param  ?string  $materialsFeeTaxClassAdvisedBy  On whose advice; null where nobody's was given.
     */
    public function __construct(
        public int $key,
        public string $id,
        public int $position,
        public ?string $name,
        public ?string $description,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $limit,
        public bool $retired,
        public ?string $seatTaxClassKey = null,
        public ?string $seatTaxClassAdvisedBy = null,
        public ?string $materialsFeeTaxClassKey = null,
        public ?string $materialsFeeTaxClassAdvisedBy = null,
    ) {}

    /**
     * Its public id, as an answer gives it.
     *
     * @throws \LogicException When the id on record is not one, which a saved level never has.
     */
    public function publicId(): PublicId
    {
        $id = PublicId::fromText($this->id);

        return $id instanceof PublicId ? $id : throw new \LogicException('A pricing level on record has a public id.');
    }

    /**
     * The same level at other prices, as the rule of how a person comes and who it is for leaves them
     * ({@see SessionDetails::pricesOf()}).
     *
     * @param  ?Money  $member  A member's price; null for none.
     * @param  ?Money  $nonmember  A nonmember's price; null for none.
     * @param  ?Money  $materials  The materials fee; null for none.
     */
    public function withPrices(?Money $member, ?Money $nonmember, ?Money $materials): self
    {
        return new self($this->key, $this->id, $this->position, $this->name, $this->description, $member, $nonmember, $materials, $this->limit, $this->retired,
            $this->seatTaxClassKey, $this->seatTaxClassAdvisedBy, $this->materialsFeeTaxClassKey, $this->materialsFeeTaxClassAdvisedBy);
    }

    /**
     * The seat's price a person pays: a member's for one priced as a member, and otherwise a nonmember's,
     * or a member's where the level has none for nonmembers; null where it states none.
     *
     * @param  SessionPriceFor  $for  Which price the person pays.
     */
    public function seatPrice(SessionPriceFor $for): ?Money
    {
        return $for === SessionPriceFor::Member ? $this->memberPrice : ($this->nonmemberPrice ?? $this->memberPrice);
    }

    /**
     * What a person pays for a seat of it with its materials, in minor units: the seat's price and the
     * materials fee, each none where it states none.
     *
     * @param  SessionPriceFor  $for  Which price the person pays.
     */
    public function total(SessionPriceFor $for): int
    {
        return ($this->seatPrice($for)->amount ?? 0) + ($this->materialsFee->amount ?? 0);
    }

    /**
     * What a person pays for a seat of it with its materials, as an amount; null where it states neither a
     * seat's price for them nor a materials fee.
     *
     * @param  SessionPriceFor  $for  Which price the person pays.
     */
    public function totalMoney(SessionPriceFor $for): ?Money
    {
        $currency = $this->seatPrice($for)->currency ?? $this->materialsFee?->currency;

        return $currency === null ? null : new Money($this->total($for), $currency);
    }

    /**
     * The level as written: kept by its id where it is the same record's, with its tax classes where a
     * copy carries them.
     *
     * @param  bool  $keepId  Whether it names its own id, as a change of the same owner does; false for a copy, which makes a level of its own.
     * @param  bool  $keepTaxClasses  Whether a copy carries the classes its lines are set apart in, as a repeat does.
     */
    public function asInput(bool $keepId, bool $keepTaxClasses): PricingLevelInput
    {
        return new PricingLevelInput(
            $keepId ? $this->id : null,
            $this->name,
            $this->description,
            $this->memberPrice,
            $this->nonmemberPrice,
            $this->materialsFee,
            $this->limit,
            $keepTaxClasses ? $this->seatTaxClassKey : null,
            $keepTaxClasses ? $this->seatTaxClassAdvisedBy : null,
            $keepTaxClasses ? $this->materialsFeeTaxClassKey : null,
            $keepTaxClasses ? $this->materialsFeeTaxClassAdvisedBy : null,
        );
    }

    /**
     * The level's public id, as a reference names it.
     */
    #[\Override]
    public function referenceId(): PublicId
    {
        return $this->publicId();
    }

    /**
     * The level's name, as a reference names it: "Standard" where its session has it alone and gave it none.
     */
    #[\Override]
    public function referenceName(): string
    {
        return $this->name ?? self::DEFAULT_NAME;
    }
}
