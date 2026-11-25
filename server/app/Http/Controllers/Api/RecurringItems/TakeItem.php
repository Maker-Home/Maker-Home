<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\RecurringItems;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\InvoiceLineType;
use App\Http\Requests\RecurringItems\TakeItemRequest;
use App\Http\Resources\RecurringItems\ItemTaken;
use App\Models\People\Person;
use App\Services\Items\Items;
use App\Services\Items\RecurringItemAnswers;
use App\Services\Items\RecurringItems;
use App\Services\Payments\ChargeMatters;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use App\Support\Items\ItemTake;
use App\Support\Refusal;

/**
 * Take an item for a person, or give one (docs/design.md SVC-2, SVC-3, PAY-18, PAY-33, POR-20): a member
 * in good standing takes it for themselves, or the person who pays for them does, and anyone signed in
 * takes an item anyone may take. A price paid once raises one line whose record is the item, charged to
 * the saved method, and makes no recurring item, so the answer's recurring item is null. A recurring
 * donation is charged whole on the day it is given, and on that day each month. A price with no amount
 * takes the amount the giver chooses. Where the item has numbered units the
 * first free one is held for them at once. The days up to the day before the next billing day are charged
 * to the saved method of the person who pays for the holder, so the holding then renews with whatever
 * else is due that day; the answer is the holding and the charge, not yet settled, which the client reads
 * until it is. Should the charge fail or be dropped, the take is undone and the unit is free again. A take
 * priced at nothing orders no charge.
 *
 * Only the payer's own method is charged, by the payer: anyone else orders the charge only where they hold
 * the permission to charge every record, as an admin's role gives it, and the charge is recorded under them. A
 * caller who is neither the holder nor the person who pays for them is asked a recent reauthentication by the
 * layer; so a member of a household who does not pay for it takes nothing that costs
 * money by themselves (PRM-14, PAY-19). That admin charges an item's line only where their roles manage
 * the matter of the line the take makes, as every admin who charges another person's saved method
 * (PAY-19): a recurring item's term, a fee for a price paid once, a donation for a donation's. Two people
 * taking the last unit at once: one holds it and the other
 * is answered that none is free. The units the item's waitlist asks are free to nobody else; a person
 * offered a unit takes it here, which ends their entry once the unit is taken: at once where nothing is
 * charged, and otherwise once the charge has paid it, so a card declined keeps their place and their offer
 * until it runs out; one whose offer ran out is answered so, and keeps their place (SVC-10). While the charge an earlier take or
 * assignment of the same item for the same person ordered is not settled, a take that would charge is
 * refused as `paymentUnderWay`, and nothing is charged (PAY-16). An item only admins give is not taken this way. It is refused without an
 * `Idempotency-Key` (API-4). A take sends the total its preview gave, `expectedTotal`, and where what it
 * would charge now is not that amount it is refused `priceChanged` with the new total, and nothing is
 * written, held or charged.
 */
final readonly class TakeItem
{
    /**
     * @param  Items  $items  The term.
     * @param  RecurringItems  $holdings  Takes it.
     * @param  RecurringItemAnswers  $answers  The answer.
     * @param  PersonRecords  $people  The caller.
     * @param  PermissionAnswer  $permissions  Whether a caller who does not pay holds the permission to charge every record, and may see who pays.
     * @param  ChargeMatters  $matters  Whether that caller may charge for an item's line.
     */
    public function __construct(
        private Items $items,
        private RecurringItems $holdings,
        private RecurringItemAnswers $answers,
        private PersonRecords $people,
        private PermissionAnswer $permissions,
        private ChargeMatters $matters,
    ) {}

    /**
     * Take it.
     *
     * @param  TakeItemRequest  $request  The term.
     * @param  Person  $personId  The person who will hold it.
     * @return ItemTaken|Refusal A refusal: `unknownReference` naming `itemPriceId` for a price or
     *                           an item not offered, or one only admins give; `malformed` naming
     *                           `amount` for an amount missing or given against the price;
     *                           `notInGoodStanding` for a person not in good standing;
     *                           `noUnitFree` where every unit is taken; `permissionMissing` for a
     *                           caller who does not pay for the holder and may not charge every
     *                           record, or the permission of an item's matter, naming it;
     *                           `paymentUnderWay` while an earlier take's charge for the same item and
     *                           person is not settled; `priceChanged`, with the total, where what it
     *                           would charge is not `expectedTotal`; what the
     *                           price quote, the ledger and the charger refuse, `noSavedMethod` among them.
     */
    public function __invoke(TakeItemRequest $request, Person $personId): ItemTaken|Refusal
    {
        $caller = Caller::of($request);
        $by = $caller->personId === null ? null : $this->people->find($caller->personId->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $found = $this->items->findTerm($request->itemPriceId());
        if ($found === null) {
            return new Refusal(RefusalCode::UnknownReference, 'That item is not offered at that price.', 'itemPriceId names no price.', ['itemPriceId' => 'No such price.']);
        }
        $price = $this->holdings->price($personId, $found[0], false, $request->amount());
        if ($price instanceof Refusal) {
            return $price;
        }
        // Asked where it charges now, or where the caller was shown a charge, which the take under its lock
        // charges only where it then charges that amount: a take this read prices at nothing is never
        // charged without these checks.
        $charges = $price->charges() || $request->expectedTotal()->amount > 0;
        $lineType = $price->line->item->type;
        $notToCharge = fn (Person $payer): ?Refusal => $this->notToCharge($caller, $by, $payer, $lineType);
        $refusal = $charges ? $notToCharge($price->payer) : null;
        if ($refusal !== null) {
            return $refusal;
        }
        $shownPayerKey = in_array(VisibilityClass::Name, $this->permissions->visibleClasses($caller, $price->payer->publicId()), true) ? $price->payer->id : null;
        // The same check is asked again under the take's lock, of the payer read there.
        $taken = $this->holdings->take(new ItemTake($personId, $found[0], $by, amount: $request->amount(), shownPayerKey: $shownPayerKey, expectedTotal: $request->expectedTotal(), notToCharge: $notToCharge));

        return $taken instanceof Refusal ? $taken : $this->answers->taken($taken, $caller);
    }

    /**
     * Why the caller may not order a take's charge on a payer's saved method, or null where they may (PAY-19,
     * API-18): a personal token its person narrowed pays only where it was given money's changing, and
     * anyone but the payer needs the permission to charge every record and that of the line's matter.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  Person  $by  The caller's person.
     * @param  Person  $payer  Who would be charged.
     * @param  InvoiceLineType  $lineType  The type of the line the take makes: a price paid once is a fee's, a donation a donation's.
     */
    private function notToCharge(Caller $caller, Person $by, Person $payer, InvoiceLineType $lineType): ?Refusal
    {
        $unpaid = TokenChoice::refusal($caller, Permission::MoneyInvoicePay, true);
        if ($unpaid !== null || $payer->id === $by->id) {
            return $unpaid;
        }
        $everyRecord = $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoicePay);
        if ($everyRecord !== true) {
            return $everyRecord;
        }
        $matters = $this->matters->allows($caller, [$lineType]);

        return $matters === true ? null : $matters;
    }
}
