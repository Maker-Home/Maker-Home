<?php

declare(strict_types=1);

namespace App\Services\Items;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\RecurringItems\RecurringItem;
use App\Models\Items\ItemPrice;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Contract\FieldPresence;
use App\Support\Items\ItemTakePrice;
use App\Support\Refusal;

/**
 * What assigning an extra item would charge, and whether the caller may assign it so (docs/design.md SVC-2,
 * SVC-3, PAY-19, R129): the one path that both the assignment, `assignItem`, and its preview,
 * `previewItemAssignment`, take, so the preview tells a caller nothing the assignment would refuse them and
 * prices it as the assignment does. Nothing is written.
 */
final readonly class ItemAssignments
{
    /**
     * @param  Items  $items  The term.
     * @param  RecurringItems  $holdings  The price of a take.
     * @param  PersonRecords  $people  The person given it.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the person, and charge or waive.
     */
    public function __construct(
        private Items $items,
        private RecurringItems $holdings,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * The person given it, the term, and what it would charge, or why the caller may not assign it.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  string  $personId  The public id of the person given it.
     * @param  string  $itemPriceId  The public id of the term.
     * @param  bool  $withoutCharge  Whether its first part of a term would be given without charge.
     * @return array{0: Person, 1: ItemPrice, 2: ItemTakePrice}|Refusal A refusal: `unknownReference`, with
     *                                                                  `fields`, for a person not on file or
     *                                                                  whom the caller may not be given, or a
     *                                                                  term not on file; what the price of
     *                                                                  an assignment refuses; `permissionMissing`
     *                                                                  where the caller may not charge every
     *                                                                  record where it would charge, or for one
     *                                                                  given without charge, waive an amount.
     */
    public function price(Caller $caller, string $personId, string $itemPriceId, bool $withoutCharge): array|Refusal
    {
        $holder = $this->people->find($personId);
        if ($holder !== null && ! $this->shown($holder, $caller)) {
            $holder = null;
        }
        $found = $this->items->findTerm($itemPriceId);
        if ($holder === null || $found === null) {
            $fields = array_filter(['personId' => $holder === null ? 'No such person.' : null, 'itemPriceId' => $found === null ? 'No such term.' : null]);

            return new Refusal(RefusalCode::UnknownReference, 'That person or service was not found.', 'personId or itemPriceId names no record; fields says which.', $fields);
        }
        $price = $this->holdings->price($holder, $found[0], true);
        if ($price instanceof Refusal) {
            return $price;
        }
        $asked = $withoutCharge ? Permission::MoneyInvoiceAdjustmentCreate : ($price->charges() ? Permission::MoneyInvoicePay : null);
        $refusal = $asked === null ? null : $this->notAllowed($caller, $asked);

        return $refusal ?? [$holder, $found[0], $price];
    }

    /**
     * Why the caller may not order an assignment's charge, or null where they may: asked again under the
     * item's lock where the assignment comes to charge there, so one read here as charging nothing, as an
     * included one, never charges, nor spends the payer's credit, for a caller who may not charge.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function notToCharge(Caller $caller): ?Refusal
    {
        return $this->notAllowed($caller, Permission::MoneyInvoicePay);
    }

    /**
     * Why the caller may not charge, or waive, for every record, or null where they may.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Permission  $asked  The permission to charge, or to waive an amount.
     */
    private function notAllowed(Caller $caller, Permission $asked): ?Refusal
    {
        // A personal token its person narrowed charges or waives only where it was given money's changing (API-18).
        $everyRecord = TokenChoice::refusal($caller, $asked, true) ?? $this->permissions->holdsForEveryRecord($caller, $asked);

        return $everyRecord === true ? null : $everyRecord;
    }

    /**
     * Whether the caller may be given a holding of the person: they see every class of the person that a
     * holding's answer needs.
     *
     * @param  Person  $holder  The person given it.
     * @param  Caller  $caller  Who is calling.
     */
    private function shown(Person $holder, Caller $caller): bool
    {
        $values = static fn (array $classes): array => array_map(static fn (VisibilityClass $class): string => $class->value, $classes);

        return array_diff($values(FieldPresence::classesToGive(RecurringItem::class)), $values($this->permissions->visibleClasses($caller, $holder->publicId()))) === [];
    }
}
