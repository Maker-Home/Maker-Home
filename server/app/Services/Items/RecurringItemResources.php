<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\RecurringItems\ItemTaken as ItemTakenResource;
use App\Http\Resources\RecurringItems\ItemUnitHolding;
use App\Http\Resources\RecurringItems\RecurringItem as RecurringItemResource;
use App\Http\Resources\RecurringItems\RecurringItemRenewal;
use App\Http\Resources\RecurringItems\RecurringItemYours;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\PaymentsReader;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Items\ItemTaken;
use App\Support\Items\ItemTakePrice;
use App\Support\Items\RecurringItemView;

/**
 * The answers of the holdings operations, each read with what it carries: a holding read whole as it
 * stands today, with what it is to the caller, a page of rows read together, a take with its charge, and a
 * unit with the holding that holds it. Which of it a caller is given is the answer writer's, by the
 * visibility classes of the people it names.
 */
final readonly class RecurringItemResources
{
    /**
     * The scopes ending a holding takes, which its operation declares (`endRecurringItem`).
     *
     * @var list<TokenScope>
     */
    public const array ENDING_SCOPES = [TokenScope::Everything];

    /**
     * The scopes renewing a holding takes, which its operation declares (`renewRecurringItem`).
     *
     * @var list<TokenScope>
     */
    public const array RENEWING_SCOPES = [TokenScope::Everything];

    /**
     * @param  RecurringItemReader  $reader  The holdings read whole.
     * @param  ItemResources  $items  The answer for a unit.
     * @param  PaymentsReader  $payments  A take's charge.
     * @param  MembershipDays  $days  Today.
     * @param  Authorizer  $permissions  Whether the caller may end each holding.
     * @param  IncludedUnits  $included  What each holding is included with.
     * @param  RecurringItems  $holdings  What renewing a holding would charge.
     * @param  RenewalCharges  $charges  Whether the caller may order a renewal's charge.
     */
    public function __construct(
        private RecurringItemReader $reader,
        private ItemResources $items,
        private PaymentsReader $payments,
        private MembershipDays $days,
        private Authorizer $permissions,
        private IncludedUnits $included,
        private RecurringItems $holdings,
        private RenewalCharges $charges,
    ) {}

    /**
     * The rows of a list for holdings, in the order given, which carry nothing of what each is to the caller.
     *
     * @param  list<RecurringItem>  $holdings  The holdings.
     * @return list<RecurringItemResource>
     */
    public function holdings(array $holdings): array
    {
        $today = $this->days->today();
        $views = $this->reader->views($holdings);
        $included = $this->included->includedWith($views);
        $open = $this->reader->withOpenLines($views);

        return array_map(static fn (RecurringItemView $view): RecurringItemResource => RecurringItemResource::of($view, $today, $included[$view->holding->id] ?? null, isset($open[$view->holding->id])), $views);
    }

    /**
     * The answer for one holding, with what it is to the caller.
     *
     * @param  RecurringItem  $holding  The holding.
     * @param  Caller  $caller  Who is calling.
     */
    public function holding(RecurringItem $holding, Caller $caller): RecurringItemResource
    {
        $view = $this->reader->views([$holding])[0];

        return RecurringItemResource::of($view, $this->days->today(), $this->included->includedWith([$view])[$holding->id] ?? null, $this->reader->withOpenLines([$view]) !== [], $this->yours($view, $caller));
    }

    /**
     * The answer for a take: the recurring item, or none for a price paid once, and its charge.
     *
     * @param  ItemTaken  $taken  The take.
     * @param  Caller  $caller  Who is calling.
     */
    public function taken(ItemTaken $taken, Caller $caller): ItemTakenResource
    {
        return new ItemTakenResource(
            $taken->holding === null ? null : $this->holding($taken->holding, $caller),
            $taken->charge === null ? null : PaymentsCharge::of($this->payments->chargeView($taken->charge)),
        );
    }

    /**
     * The answer for a unit, with the holding that holds it, given only to a caller who may read that holding
     * ({@see ItemResources::mayReadHolding()}), the one rule the list of units gives a unit's holder by; null for
     * any other, as for a unit no holding holds. The visibility classes of the people it names cut its fields
     * on top.
     *
     * @param  ItemUnit  $unit  The unit.
     * @param  Caller  $caller  Who is calling.
     */
    public function unit(ItemUnit $unit, Caller $caller): ItemUnitHolding
    {
        $holding = $this->reader->holdingOfUnit($unit);
        $answer = $holding === null || ! $this->items->mayReadHolding($caller, $holding) ? null : $this->holding($holding, $caller);

        return new ItemUnitHolding($this->items->unit($unit, $caller), $answer);
    }

    /**
     * What a holding is to the caller: whether ending it would take them, and what renewing it would
     * charge them, each by the permission function for this holding and by the scopes the operation
     * declares. Where it stands is not asked of ending: ending one that is ended already answers it as it
     * is. A renewal is given only where the holding is renewable and the price quote prices it, and, where
     * it would charge, only to a caller who may order that charge, as the press asks it
     * ({@see RenewalCharges}): a free renewal is offered to a holder who does not pay.
     *
     * @param  RecurringItemView  $view  The holding.
     * @param  Caller  $caller  Who is calling.
     */
    private function yours(RecurringItemView $view, Caller $caller): RecurringItemYours
    {
        $renewal = null;
        if ($this->permissions->checkRecord($caller, Permission::MembersRecurringItemMineRenew, $view->holding) === true && TokenChoice::admits($caller, Permission::MembersRecurringItemMineRenew, true, ...self::RENEWING_SCOPES)) {
            $price = $this->holdings->renewalPrice($view);
            $renewal = $price instanceof ItemTakePrice && (! $price->charges() || $this->charges->refusal($caller, $view) === null) ? RecurringItemRenewal::of($price) : null;
        }

        return new RecurringItemYours(
            $this->permissions->checkRecord($caller, Permission::MembersRecurringItemMineEnd, $view->holding) === true && TokenChoice::admits($caller, Permission::MembersRecurringItemMineEnd, true, ...self::ENDING_SCOPES),
            $renewal,
        );
    }
}
