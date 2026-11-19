<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Items\RecurringItemState;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\RecurringItems\ItemTaken as ItemTakenAnswer;
use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Http\Resources\RecurringItems\RecurringItem as RecurringItemAnswer;
use App\Http\Resources\RecurringItems\RecurringItemYours;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentsReader;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Items\ItemTaken;
use App\Support\Items\RecurringItemView;

/**
 * The answers of the holdings operations, each read with what it carries: a holding read whole as it
 * stands today, with what it is to the caller, a page of rows read together, a take with its charge, and a
 * unit with the holding that holds it. Which of it a caller is given is the answer writer's, by the
 * visibility classes of the people it names.
 */
final readonly class RecurringItemAnswers
{
    /**
     * The scopes ending a holding takes, which its operation declares (`endRecurringItem`).
     *
     * @var list<TokenScope>
     */
    public const array ENDING_SCOPES = [TokenScope::Everything, TokenScope::StopDonationLink];

    /**
     * @param  RecurringItemReader  $reader  The holdings read whole.
     * @param  ItemAnswers  $items  The answer for a unit.
     * @param  PaymentsReader  $payments  A take's charge.
     * @param  MembershipDays  $days  Today.
     * @param  PermissionAnswer  $permissions  Whether the caller may end each holding.
     * @param  IncludedUnits  $included  What each holding is included with.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private ItemAnswers $items,
        private PaymentsReader $payments,
        private MembershipDays $days,
        private PermissionAnswer $permissions,
        private IncludedUnits $included,
    ) {}

    /**
     * The rows of a list for holdings, in the order given, which carry nothing of what each is to the caller.
     *
     * @param  list<RecurringItem>  $holdings  The holdings.
     * @return list<RecurringItemAnswer>
     */
    public function holdings(array $holdings): array
    {
        $today = $this->days->today();
        $views = $this->reader->views($holdings);
        $included = $this->included->includedWith($views);

        return array_map(static fn (RecurringItemView $view): RecurringItemAnswer => RecurringItemAnswer::of($view, $today, $included[$view->holding->id] ?? null), $views);
    }

    /**
     * The answer for one holding, with what it is to the caller.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  Caller  $caller  Who is calling.
     */
    public function holding(RecurringItem $holding, Caller $caller): RecurringItemAnswer
    {
        $view = $this->reader->views([$holding])[0];

        return RecurringItemAnswer::of($view, $this->days->today(), $this->included->includedWith([$view])[$holding->id] ?? null, $this->yours($holding, $caller));
    }

    /**
     * The answer for a take: the recurring item, or none for a price paid once, and its charge.
     *
     * @param  ItemTaken  $taken  The take.
     * @param  Caller  $caller  Who is calling.
     */
    public function taken(ItemTaken $taken, Caller $caller): ItemTakenAnswer
    {
        return new ItemTakenAnswer(
            $taken->holding === null ? null : $this->holding($taken->holding, $caller),
            $taken->charge === null ? null : PaymentsCharge::of($this->payments->chargeView($taken->charge)),
        );
    }

    /**
     * The answer for a unit, with the holding that holds it.
     *
     * @param  ItemUnit  $unit  The unit.
     * @param  Caller  $caller  Who is calling.
     */
    public function unit(ItemUnit $unit, Caller $caller): ItemUnitHolding
    {
        $holding = $this->reader->holdingOfUnit($unit);
        $answer = $holding === null ? null : $this->holding($holding, $caller);

        return new ItemUnitHolding($this->items->unit($unit), $answer, $answer !== null && $answer->state === RecurringItemState::Active && $answer->paidThrough !== null);
    }

    /**
     * What a holding is to the caller: whether ending it would take them, by the permission function for
     * this holding and by the scopes the operation declares. Where it stands is not asked: ending one that
     * is ended already answers it as it is.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  Caller  $caller  Who is calling.
     */
    private function yours(RecurringItem $holding, Caller $caller): RecurringItemYours
    {
        return new RecurringItemYours(
            TokenChoice::admits($caller, Permission::MembersRecurringItemTake, true, ...self::ENDING_SCOPES) && $this->permissions->forRecord($caller, Permission::MembersRecurringItemTake, $holding) === true,
        );
    }
}
