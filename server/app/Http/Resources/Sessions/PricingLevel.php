<?php

declare(strict_types=1);

namespace App\Http\Resources\Sessions;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;
use App\Support\Sessions\PricingLevelDetails;

/**
 * One pricing level of a program or a session, as the API gives it (EVT-43, EVT-5): one of the
 * ways the session is registered for, with its name, a line of description, its member's price, its
 * nonmember's price and its materials fee, each before tax and any discount, and the most registrations of
 * it at one session. Zero is free, and none is not stated: a session for members states no nonmember's price.
 * Its id is what a change keeps it by and what registering names it by.
 */
#[Example(['id' => 'Bs5kD8tL', 'name' => 'Standard', 'description' => 'A seat and the materials for one project.', 'limit' => null, 'retired' => false, 'soldOut' => false])]
final readonly class PricingLevel
{
    /**
     * @param  PublicId  $id  The level's id.
     * @param  ?string  $name  What it is called; null where its record has it alone and gave it none, and no page names it.
     * @param  ?string  $description  A line that says what it gives; null for none.
     * @param  ?Money  $memberPrice  A member's price; null for none stated.
     * @param  ?Money  $nonmemberPrice  A nonmember's price; null for none stated.
     * @param  ?Money  $materialsFee  The materials fee, a line of its own beside the seat; null for none.
     * @param  ?int  $limit  The most registrations of it at one session, counted as seats are; null for no such number.
     * @param  bool  $retired  Whether it is retired: offered to nobody new and kept by the people registered as it. A retired level is answered only to a caller who manages its program or its session.
     * @param  ?bool  $soldOut  Whether its number is reached at this session, so choosing it is refused; given on a session's read, and left out of a program's.
     */
    public function __construct(
        public PublicId $id,
        public ?string $name,
        public ?string $description,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $limit,
        public bool $retired,
        #[MayBeLeftOut] #[Derived] public ?bool $soldOut = null,
    ) {}

    /**
     * The answer for a level.
     *
     * @param  PricingLevelDetails  $level  The level, priced as the rule leaves it.
     * @param  ?bool  $soldOut  Whether it is sold out at the event; null on a program's read.
     */
    public static function of(PricingLevelDetails $level, ?bool $soldOut = null): self
    {
        return new self(
            $level->publicId(),
            $level->name,
            $level->description,
            $level->memberPrice === null ? null : Money::of($level->memberPrice),
            $level->nonmemberPrice === null ? null : Money::of($level->nonmemberPrice),
            $level->materialsFee === null ? null : Money::of($level->materialsFee),
            $level->limit,
            $level->retired,
            $soldOut,
        );
    }
}
