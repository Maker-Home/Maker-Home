<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Requests\RecurringItems\AssignItemRequest;
use App\Http\Resources\RecurringItems\ItemTaken;
use App\Http\Resources\RecurringItems\RecurringItem;
use App\Models\People\Person;
use App\Services\Items\Items;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItems;
use App\Support\Api\Caller;
use App\Support\Api\TokenChoice;
use App\Support\Contract\FieldPresence;
use App\Support\Items\ItemTake;
use App\Support\Refusal;

/**
 * Assign an extra item to a person (docs/design.md SVC-2, SVC-3, D197): an admin gives it, an item
 * only admins give among them, to anyone, in good standing or not. Where the item has numbered units
 * the first free one is held at once. Charged, the days up to the day before the next billing day are
 * charged to the saved method of the person who pays for the holder, the charge recorded under the admin,
 * who holds the permission to charge every record; given without charge, with the reason, the first part
 * of a term is recorded as given, under the permission to waive an amount; its later terms are billed as
 * any other. The answer is the holding and its charge, or none. While the charge an earlier take or
 * assignment of the same item for the same person ordered is not settled, an assignment that would charge
 * is refused as `paymentUnderWay`, and nothing is charged (PAY-16).
 *
 * A person who does not exist, or whom the caller may not be given, is `unknownReference`, exactly as one
 * not on file, before anything is written (R129, SEC-10). It asks a recent reauthentication, and is refused without
 * an `Idempotency-Key` (API-4).
 */
final readonly class AssignItem
{
    /**
     * @param  Items  $items  The term.
     * @param  RecurringItems  $holdings  Assigns it.
     * @param  RecurringItemAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The person given it, and the admin.
     * @param  PermissionAnswer  $permissions  Whether the admin may see the person, and charge or waive.
     */
    public function __construct(
        private Items $items,
        private RecurringItems $holdings,
        private RecurringItemAnswers $answers,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * Assign it.
     *
     * @param  AssignItemRequest  $request  The person, the term, and whether it is given without charge, with why.
     * @return ItemTaken|Refusal A refusal: `unknownReference` for a person or a term not on file,
     *                           or a term or an item not offered; `noUnitFree` where every unit
     *                           is taken; `permissionMissing` where the admin may not charge every
     *                           record, or for one given without charge, waive an amount;
     *                           `paymentUnderWay` while an earlier take's charge for the same item and
     *                           person is not settled; what the
     *                           price quote, the ledger and the charger refuse, `noSavedMethod`
     *                           among them.
     */
    public function __invoke(AssignItemRequest $request): ItemTaken|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        $holder = $this->people->find($request->personId());
        if ($holder !== null && ! $this->shown($holder, $caller)) {
            $holder = null;
        }
        $found = $this->items->findTerm($request->itemPriceId());
        if ($holder === null || $found === null) {
            $fields = array_filter(['personId' => $holder === null ? 'No such person.' : null, 'itemPriceId' => $found === null ? 'No such term.' : null]);

            return new Refusal(RefusalCode::UnknownReference, 'That person or service was not found.', 'personId or itemPriceId names no record; fields says which.', $fields);
        }
        $price = $this->holdings->price($holder, $found[0], true);
        if ($price instanceof Refusal) {
            return $price;
        }
        $asked = $request->withoutCharge() ? Permission::MoneyInvoiceAdjust : ($price->charges() ? Permission::MoneyInvoicePay : null);
        if ($asked !== null) {
            // A personal token its person narrowed charges or waives only where it was given money's changing (API-18).
            $everyRecord = TokenChoice::refusal($caller, $asked, true) ?? $this->permissions->holdsForEveryRecord($caller, $asked);
            if ($everyRecord !== true) {
                return $everyRecord;
            }
        }
        $shownPayerKey = in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $price->payer->publicId()), true) ? $price->payer->id : null;
        $taken = $this->holdings->take(new ItemTake($holder, $found[0], $by, true, $request->withoutCharge(), $request->reason(), shownPayerKey: $shownPayerKey));

        return $taken instanceof Refusal ? $taken : $this->answers->taken($taken, $caller);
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
