<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Enums\Items\ItemTakenBy;
use App\Http\Requests\ApiRequest;
use App\Services\Items\ItemPictures;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NotARecord;
use App\Support\Contract\PartOf;
use App\Support\Items\ItemChange;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of changing an item (SVC-1, SVC-3, PAY-67): only the fields sent are
 * changed, and a change that sends none is refused. The prices sent are the prices it is offered at from
 * then, whole, and so are its included units (SVC-11). Whether it hands out numbered units and whether it
 * is a donation are never changed, and its tax class is set by the tax table's own operation.
 */
#[Example(['description' => 'A shared locker in the wood shop, big enough for a toolbox.', 'prices' => [['term' => 'monthly', 'price' => 2500]], 'includedUnits' => [['type' => 'plan', 'planId' => 'Pm3xR7cV', 'units' => 1]]])]
#[MinimumFields(1)]
#[Describes('Only the properties sent are changed. Whether an item hands out numbered units, and whether it is a donation, are never changed.')]
#[Describes('What the item is called; an item always has a name.', field: 'name', checkedBeyondRules: true)]
#[Describes('What it is, in a sentence or two; null clears it.', field: 'description', checkedBeyondRules: true)]
#[Describes('The prices it is offered at from now, the whole list, a term more than once at different amounts. A price whose term and amount are both in the list keeps its id; one left out is taken off, and kept as not offered; one that is new gets an id of its own. The same term at the same amount twice, or with no amount twice, is refused with invalidArgument. An item with numbered units is offered by the month or by the year, and only a donation at an amount the giver chooses; anything else is refused with invalidArgument.', field: 'prices', checkedBeyondRules: true)]
#[Describes('How the price is paid: once, or each month or each year while it recurs.', field: 'prices.*.term')]
#[Describes('The amount of one term, a count of minor units of the organization\'s currency, nothing or more; null where the giver chooses the amount, which only a donation may.', field: 'prices.*.price')]
#[Describes('Who may take it.', field: 'takenBy')]
#[Describes('How long past the last paid day a recurring item of it is in grace, in seconds.', field: 'gracePeriodSeconds')]
#[Describes(ItemFields::CLEAR_DAYS_WORDS.' A unit to be cleared already is to be cleared by the day the new number gives.', field: 'clearDays')]
#[Describes('Whether it may be taken now. A recurring item of it already made is not ended by this.', field: 'offered')]
#[Describes(ItemFields::SHOWN_IN_STORE_WORDS, field: 'shownInStore')]
#[Describes('The ids of its pictures, every one and each once, in the order to show; the first is the one the Store shows. Any other list is refused with invalidArgument.', field: 'pictureIds', checkedBeyondRules: true)]
#[Describes('The id of one of its pictures.', field: 'pictureIds.*')]
#[Describes('The units of the item included without charge, the whole list, at most 25 rows, each plan, role or certification once. Only an item with numbered units includes units; on any other, a record given twice, or a row that names its record by another type\'s field, it is refused with invalidArgument, and a plan that does not exist, or a role or a certification that does not exist or is retired, with unknownReference. A plan\'s units are for the membership on it as a whole, however many people it covers: anyone on it may take one until all are taken. A role\'s units are for each person who holds it, everywhere or for one area, while they hold it, and a certification\'s for each person whose holding of it counts, current or due for renewal; a term given under one runs no later than the day before the role\'s holding ends, or the last day the certification is valid. A person covered by several rows has the room of each, tried plan first, then roles, then certifications. Lowering or leaving out a row refuses nothing: a holding already given a term under it keeps that term, and is covered again, or not, on its next due day. Where a row has fewer units than are held under it, the holdings included earliest under it keep theirs, by when each was first included under it, whatever their due days, and a holding a row still covers stays under it; the others are told once and are billed or end at their next due day. A row left out that a holding\'s term names is kept as not offered, gives no room, and is not listed here; the holding\'s includedWith still names what it was included with. Sending that record again makes a new row.', field: 'includedUnits', checkedBeyondRules: true)]
#[Describes('What the units are included with: plan, role or certification. The row names that record by planId, roleId or certificationId, and by no other.', field: 'includedUnits.*.type')]
#[Describes('The id of the plan that includes them, for the type plan.', field: 'includedUnits.*.planId')]
#[Describes('The id of the role that includes them, for the type role.', field: 'includedUnits.*.roleId')]
#[Describes('The id of the certification that includes them, for the type certification.', field: 'includedUnits.*.certificationId')]
#[Describes('How many units, one or more.', field: 'includedUnits.*.units')]
#[PartOf('pictureIds', 'itemId')]
#[NotARecord('includedUnits.*.planId', 'The item\'s own step finds the record of each row with the rows the item holds, so that a row it holds whose role or certification was retired since is kept, and answers one not on record as the body step does.')]
#[NotARecord('includedUnits.*.roleId', 'The item\'s own step finds the record of each row with the rows the item holds, so that a row it holds whose role or certification was retired since is kept, and answers one not on record as the body step does.')]
#[NotARecord('includedUnits.*.certificationId', 'The item\'s own step finds the record of each row with the rows the item holds, so that a row it holds whose role or certification was retired since is kept, and answers one not on record as the body step does.')]
final class ChangeItemRequest extends ApiRequest
{
    /**
     * The fields, each optional.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'name' => ['sometimes', 'string', 'min:1', 'max:'.ItemFields::NAME_LENGTH],
            'description' => ['sometimes', 'nullable', 'string', 'min:1', 'max:'.ItemFields::DESCRIPTION_LENGTH],
            ...ItemFields::priceRules(false),
            'takenBy' => ['sometimes', Rule::enum(ItemTakenBy::class)],
            'gracePeriodSeconds' => ['sometimes', 'integer:strict', 'min:0', 'max:'.ItemFields::MOST_GRACE_SECONDS],
            'clearDays' => ['sometimes', 'integer:strict', 'min:0', 'max:'.ItemFields::MOST_CLEAR_DAYS],
            'offered' => ['sometimes', 'boolean:strict'],
            'shownInStore' => ['sometimes', 'boolean:strict'],
            'pictureIds' => ['sometimes', 'array', 'list', 'max:'.ItemPictures::MOST],
            'pictureIds.*' => ['string', 'max:64'],
            ...ItemFields::includedUnitRules(),
        ];
    }

    /**
     * The checks the rules cannot state: a name or a description sent is not empty, and no term, no
     * picture and no record of its included units is given twice, and each row of them names its record by its type's field.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'name' => ItemFields::notEmpty($this->input('name') === '', 'name', 'An item has a name.'),
            'description' => ItemFields::notEmpty($this->input('description') === '', 'description', 'A description says something, or is null.'),
            'prices' => ItemFields::pricesOnceEach($this->input('prices')),
            'includedUnits' => ItemFields::includedOnceEach($this->input('includedUnits')),
            'pictureIds' => function (Validator $validator): void {
                $ids = $this->input('pictureIds');
                if (is_array($ids) && count($ids) !== count(array_unique(array_map(serialize(...), $ids)))) {
                    $validator->errors()->add('pictureIds', 'Each picture is given once.');
                }
            },
        ];
    }

    /**
     * The change asked for.
     */
    public function change(): ItemChange
    {
        $name = $this->validated('name');
        $takenBy = $this->validated('takenBy');
        $grace = $this->validated('gracePeriodSeconds');
        $offered = $this->validated('offered');
        $shown = $this->validated('shownInStore');
        $clearDays = $this->validated('clearDays');
        $description = $this->validated('description');

        return new ItemChange(
            name: is_string($name) ? $name : null,
            terms: $this->has('prices') ? ItemFields::terms((array) $this->validated('prices')) : null,
            takenBy: is_string($takenBy) ? ItemTakenBy::from($takenBy) : null,
            gracePeriodSeconds: is_int($grace) ? $grace : null,
            offered: is_bool($offered) ? $offered : null,
            describes: $this->has('description'),
            description: is_string($description) ? $description : null,
            pictureIds: $this->has('pictureIds') ? array_values(array_map(strval(...), (array) $this->validated('pictureIds'))) : null,
            includedUnits: $this->has('includedUnits') ? ItemFields::includedUnits((array) $this->validated('includedUnits')) : null,
            shownInStore: is_bool($shown) ? $shown : null,
            clearDays: is_int($clearDays) ? $clearDays : null,
        );
    }
}
