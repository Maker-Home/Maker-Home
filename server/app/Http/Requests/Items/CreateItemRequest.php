<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Enums\Items\ItemTakenBy;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NotARecord;
use App\Support\Items\NewItem;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making an item of the Store (docs/design.md D307, POR-20, SVC-1, SVC-3, PAY-18, PAY-67):
 * its name and description, whether it is a donation, the prices it is offered at, whether it hands out
 * numbered units, who may take it, its grace in seconds, the days to clear a unit (SVC-15), whether it is offered, whether the Store shows
 * it (SVC-13), and the units of it included
 * with plans (SVC-11). Every price is in the
 * organization's currency. Its tax class is not set here: the tax table sets an item apart. Numbers and
 * flags are taken only as JSON numbers and booleans.
 */
#[Describes('What the item is called.', field: 'name')]
#[Describes('What it is, in a sentence or two; left out or null for none.', field: 'description', checkedBeyondRules: true)]
#[Describes('Whether it is a donation, toward a purpose or of any amount. It never changes once the item is made. A donation hands out no numbered units, or it is refused with invalidArgument.', field: 'donation')]
#[Describes('The prices it is offered at: once, by the month or by the year, in any mix, a term more than once at different amounts: a sticker pack may be sold once, a small item offered by the year alone, a donation given once at several small amounts. The same term at the same amount twice, or with no amount twice, is refused with invalidArgument. An item with numbered units is offered by the month or by the year, and only a donation at an amount the giver chooses; anything else is refused with invalidArgument.', field: 'prices', checkedBeyondRules: true)]
#[Describes('How the price is paid: once, or each month or each year while it recurs.', field: 'prices.*.term')]
#[Describes('The amount of one term, a count of minor units of the organization\'s currency, nothing or more; null where the giver chooses the amount, which only a donation may.', field: 'prices.*.price')]
#[Describes('Whether it hands out numbered units, such as totes, so that it is limited to them. It never changes once the item is made.', field: 'numbered')]
#[Describes('Who may take it: members in good standing, as most items are, only a person an admin gives it to, or anyone, a member or not.', field: 'takenBy')]
#[Describes('How long past the last paid day a recurring item of it is in grace, in seconds.', field: 'gracePeriodSeconds')]
#[Describes(ItemFields::CLEAR_DAYS_WORDS.' Left out, 30.', field: 'clearDays')]
#[Describes('Whether it may be taken once it is made; left out, it may.', field: 'offered')]
#[Describes(ItemFields::SHOWN_IN_STORE_WORDS.' Left out, it is shown.', field: 'shownInStore')]
#[Describes('The units of the item included without charge, the whole list, at most 25 rows, each plan, role or certification once. Only an item with numbered units includes units; on any other, a record given twice, or a row that names its record by another type\'s field, it is refused with invalidArgument, and a plan that does not exist, or a role or a certification that does not exist or is retired, with unknownReference. A plan\'s units are for the membership on it as a whole, however many people it covers: anyone on it may take one until all are taken. A role\'s units are for each person who holds it, everywhere or for one area, while they hold it, and a certification\'s for each person whose holding of it counts, current or due for renewal; a term given under one runs no later than the day before the role\'s holding ends, or the last day the certification is valid. A person covered by several rows has the room of each, tried plan first, then roles, then certifications. Lowering or leaving out a row refuses nothing: a holding already given a term under it keeps that term, and is covered again, or not, on its next due day. Where a row has fewer units than are held under it, the holdings included earliest under it keep theirs, by when each was first included under it, whatever their due days, and a holding a row still covers stays under it; the others are told once and are billed or end at their next due day. A row left out that a holding\'s term names is kept as no longer offered, gives no room, and is no longer listed here; the holding\'s includedWith still names what it was included with. Sending that record again makes a new row.', field: 'includedUnits', checkedBeyondRules: true)]
#[Describes('What the units are included with: plan, role or certification. The row names that record by planId, roleId or certificationId, and by no other.', field: 'includedUnits.*.type')]
#[Describes('The id of the plan that includes them, for the type plan.', field: 'includedUnits.*.planId')]
#[Describes('The id of the role that includes them, for the type role.', field: 'includedUnits.*.roleId')]
#[Describes('The id of the certification that includes them, for the type certification.', field: 'includedUnits.*.certificationId')]
#[Describes('How many units, one or more.', field: 'includedUnits.*.units')]
#[InputDefault('offered', true)]
#[InputDefault('shownInStore', true)]
#[InputDefault('donation', false)]
#[InputDefault('clearDays', 30)]
#[Example(['name' => 'Storage bin', 'description' => 'One tote on the rack by the door.', 'donation' => false, 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 1209600])]
#[NotARecord('includedUnits.*.planId', 'The item\'s own step finds the record of each row with the rows the item holds, so that a row it holds whose role or certification was retired since is kept, and answers one not on record as the body step does.')]
#[NotARecord('includedUnits.*.roleId', 'The item\'s own step finds the record of each row with the rows the item holds, so that a row it holds whose role or certification was retired since is kept, and answers one not on record as the body step does.')]
#[NotARecord('includedUnits.*.certificationId', 'The item\'s own step finds the record of each row with the rows the item holds, so that a row it holds whose role or certification was retired since is kept, and answers one not on record as the body step does.')]
final class CreateItemRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:1', 'max:'.ItemFields::NAME_LENGTH],
            'description' => ['sometimes', 'nullable', 'string', 'min:1', 'max:'.ItemFields::DESCRIPTION_LENGTH],
            'donation' => ['sometimes', 'boolean:strict'],
            ...ItemFields::priceRules(true),
            'numbered' => ['required', 'boolean:strict'],
            'takenBy' => ['required', Rule::enum(ItemTakenBy::class)],
            'gracePeriodSeconds' => ['required', 'integer:strict', 'min:0', 'max:'.ItemFields::MOST_GRACE_SECONDS],
            'clearDays' => ['sometimes', 'integer:strict', 'min:0', 'max:'.ItemFields::MOST_CLEAR_DAYS],
            'offered' => ['sometimes', 'boolean:strict'],
            'shownInStore' => ['sometimes', 'boolean:strict'],
            ...ItemFields::includedUnitRules(),
        ];
    }

    /**
     * The checks the rules cannot state: a description sent is not empty, no term and no record of its
     * included units is given twice, and each row of them names its record by its type's field.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'description' => ItemFields::notEmpty($this->input('description') === '', 'description', 'A description says something, or is null.'),
            'prices' => ItemFields::pricesOnceEach($this->input('prices')),
            'includedUnits' => ItemFields::includedOnceEach($this->input('includedUnits')),
        ];
    }

    /**
     * The item to make.
     */
    public function item(): NewItem
    {
        $description = $this->validated('description');

        return new NewItem(
            name: (string) $this->validated('name'),
            terms: ItemFields::terms((array) $this->validated('prices')),
            numbered: $this->validated('numbered') === true,
            takenBy: ItemTakenBy::from((string) $this->validated('takenBy')),
            gracePeriodSeconds: (int) $this->validated('gracePeriodSeconds'),
            offered: $this->validated('offered', InputDefault::of(self::class, 'offered')) === true,
            clearDays: (int) $this->validated('clearDays', InputDefault::of(self::class, 'clearDays')),
            description: is_string($description) ? $description : null,
            donation: $this->validated('donation', InputDefault::of(self::class, 'donation')) === true,
            includedUnits: ItemFields::includedUnits((array) $this->validated('includedUnits', [])),
            shownInStore: $this->validated('shownInStore', InputDefault::of(self::class, 'shownInStore')) === true,
        );
    }
}
