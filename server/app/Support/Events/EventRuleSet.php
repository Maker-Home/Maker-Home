<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Support\EventGround\CourseFacts;
use App\Support\EventGround\WhoCanCome;
use App\Support\Memberships\Money;

/**
 * What an event is, who can come and what it costs, as it is read at this moment (docs/design.md EVT-1,
 * EVT-2, EVT-6, R570, P6): its title, its text, its categories, who can come, whether its place's agreements are asked,
 * its prices, its materials fee, the length of a meeting and its seats. A general event's are its own; a
 * class's are its course's until it is over or canceled, and then what it ran at, recorded on it once. The
 * prices and seats are as how a person comes and who it is for leave them
 * ({@see EventFacts::pricesAndSeats()}). The tax class its seat and its materials fee are set apart in
 * (PAY-67) are a general event's own and a class's course's always, never recorded on a class: a line
 * already priced keeps the class it was priced in (PAY-66).
 */
final readonly class EventRuleSet
{
    /**
     * @param  string  $title  What it is called: a class's course's name, or the name it ran under.
     * @param  string  $description  Plain text.
     * @param  list<int>  $categoryKeys  The row keys of its categories, in the order they were named.
     * @param  WhoCanCome  $whoCanCome  Who can come.
     * @param  bool  $agreementsAsked  Whether it asks the agreements the place it is held in requires (its course's documents are asked either way): its course's for a class, its own for a general event.
     * @param  ?CourseFacts  $course  A class's course; null for a general event.
     * @param  ?int  $seats  How many people may attend, an instructor never among them; null for no limit.
     * @param  ?Money  $memberPrice  A member's price; null for none.
     * @param  ?Money  $nonmemberPrice  A nonmember's price; null for none.
     * @param  ?Money  $materialsFee  The materials fee; null for none.
     * @param  ?int  $lengthSeconds  How long a meeting lasts where its end is not given; null for none.
     * @param  ?string  $seatTaxClassKey  The tax class its seat is set apart in; null for the class of its type.
     * @param  ?string  $materialsFeeTaxClassKey  The tax class its materials fee is set apart in; null for the
     *                                            class of its type.
     */
    public function __construct(
        public string $title,
        public string $description,
        public array $categoryKeys,
        public WhoCanCome $whoCanCome,
        public bool $agreementsAsked,
        public ?CourseFacts $course,
        public ?int $seats,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $lengthSeconds,
        public ?string $seatTaxClassKey,
        public ?string $materialsFeeTaxClassKey,
    ) {}
}
