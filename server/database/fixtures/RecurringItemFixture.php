<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Models\Items\ItemPrice;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\People\Person;
use App\Services\Items\RecurringItems;
use App\Services\Memberships\MembershipDays;
use App\Support\Items\ItemTake;
use App\Support\Items\ItemTaken;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\Refusal;

/**
 * Holdings of extra items for tests (docs/codingStandards.md, Tests), built through the holdings part's
 * own item as an operation would build them, never by writing rows: a take by its holder, an admin's
 * assignment without charge, and a holding an import brought.
 *
 * The caller sets who is acting, the organization's currency and, for a take that charges, the holder's
 * payer's saved method.
 */
final readonly class RecurringItemFixture
{
    /**
     * @param  RecurringItems  $holdings  The holdings.
     * @param  MembershipDays  $days  Today.
     */
    public function __construct(
        private RecurringItems $holdings,
        private MembershipDays $days,
    ) {}

    /**
     * An item taken by its holder, who is in good standing: charged where its price is above nothing.
     *
     * @param  Person  $holder  Who takes it.
     * @param  ItemPrice  $term  The term.
     * @param  ?Person  $by  Who acts; the holder when null.
     */
    public function taken(Person $holder, ItemPrice $term, ?Person $by = null): ItemTaken
    {
        return $this->accepted($this->holdings->take(new ItemTake($holder, $term, $by ?? $holder, self::shown($this->holdings, $holder, $term))));
    }

    /**
     * An item an admin gave a person without charge, its first part of a term recorded as given.
     *
     * @param  Person  $holder  Who is given it.
     * @param  ItemPrice  $term  The term.
     * @param  Person  $by  The admin.
     */
    public function given(Person $holder, ItemPrice $term, Person $by): RecurringItem
    {
        return $this->accepted($this->holdings->take(new ItemTake($holder, $term, $by, self::shown($this->holdings, $holder, $term, true, true), true, true, 'A sample assignment.')))->holding
            ?? throw new \LogicException('An assignment makes a recurring item.');
    }

    /**
     * The amount a take or an assignment sends as shown, as its preview would give it now: what it charges
     * less the payer's credit, or 0 where it is given without charge or the price refuses, so a take built
     * here is held to its price as a caller's is.
     *
     * @param  RecurringItems  $holdings  The holdings.
     * @param  Person  $holder  Who would hold it.
     * @param  ItemPrice  $term  The term.
     * @param  bool  $assigned  Whether an admin assigns it.
     * @param  bool  $withoutCharge  Whether it is given without charge.
     * @param  ?int  $amount  The amount the giver chose, where the price has none.
     */
    public static function shown(RecurringItems $holdings, Person $holder, ItemPrice $term, bool $assigned = false, bool $withoutCharge = false, ?int $amount = null): Money
    {
        $price = $withoutCharge ? null : $holdings->price($holder, $term, $assigned, $amount);

        return $price === null || $price instanceof Refusal ? new Money(0, $term->price_currency) : new Money($price->amountDue(), $price->line->total()->currency);
    }

    /**
     * A holding an import brought, billed by the store it came from, paid from some days ago to some days on.
     *
     * @param  Person  $holder  Who holds it.
     * @param  ItemPrice  $term  The term.
     * @param  ?ItemUnit  $unit  Its unit, for an item with numbered units.
     * @param  int  $paidUntilDays  The last day paid for, counted from today.
     */
    public function brought(Person $holder, ItemPrice $term, ?ItemUnit $unit, int $paidUntilDays = 20): RecurringItem
    {
        $today = $this->days->today();

        return $this->accepted($this->holdings->bring($holder, $term, $unit, MembershipDetails::addDays($today, -30), MembershipDetails::addDays($today, $paidUntilDays)));
    }

    /**
     * The record an item answered, where it did not refuse.
     *
     * @template TRecord of object
     *
     * @param  TRecord|Refusal  $answer  The answer.
     * @return TRecord
     *
     * @throws \LogicException When the answer is a refusal.
     */
    private function accepted(object $answer): object
    {
        if ($answer instanceof Refusal) {
            throw new \LogicException("The fixture was refused: {$answer->code->value}, {$answer->devMessage}");
        }

        return $answer;
    }
}
