<?php

declare(strict_types=1);

namespace App\Http\Requests\Items;

use App\Enums\Items\ItemTakenBy;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Items\NewItem;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * The input of making an item of the Store (docs/design.md D307, POR-20, SVC-1, SVC-3, PAY-18, PAY-67):
 * its name and description, whether it is a donation, the prices it is offered at, whether it hands out
 * numbered units, who may take it, its grace in seconds, and whether it is offered. Every price is in the
 * organization's currency. Its tax class is not set here: the tax table sets an item apart. Numbers and
 * flags are taken only as JSON numbers and booleans.
 */
#[Describes('What the item is called.', field: 'name')]
#[Describes('What it is, in a sentence or two; left out or null for none.', field: 'description', checkedBeyondRules: true)]
#[Describes('Whether it is a donation, toward a purpose or of any amount. It never changes once the item is made. A donation hands out no numbered units, or it is refused with malformed.', field: 'donation')]
#[Describes('The prices it is offered at: once, by the month or by the year, in any mix, a term more than once at different amounts: a sticker pack may be sold once, a small item offered by the year alone, a donation given once at several small amounts. The same term at the same amount twice, or with no amount twice, is refused with malformed. An item with numbered units is offered by the month or by the year, and only a donation at an amount the giver chooses; anything else is refused with malformed.', field: 'prices', checkedBeyondRules: true)]
#[Describes('How the price is paid: once, or each month or each year while it recurs.', field: 'prices.*.term')]
#[Describes('The amount of one term, a count of minor units of the organization\'s currency, nothing or more; null where the giver chooses the amount, which only a donation may.', field: 'prices.*.price')]
#[Describes('Whether it hands out numbered units, such as totes, so that it is limited to them. It never changes once the item is made.', field: 'numbered')]
#[Describes('Who may take it: members in good standing, as most items are, only a person an admin gives it to, or anyone, a member or not.', field: 'takenBy')]
#[Describes('How long past the last paid day a recurring item of it is in grace, in seconds.', field: 'gracePeriodSeconds')]
#[Describes('Whether it may be taken once it is made; left out, it may.', field: 'offered')]
#[InputDefault('offered', true)]
#[InputDefault('donation', false)]
#[Example(['name' => 'Storage tote', 'description' => 'One tote on the rack by the door.', 'donation' => false, 'prices' => [['term' => 'yearly', 'price' => 6000]], 'numbered' => true, 'takenBy' => 'membersInGoodStanding', 'gracePeriodSeconds' => 1209600])]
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
            'offered' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The checks the rules cannot state: a description sent is not empty, and no term is given twice.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return [
            'description' => ItemFields::notEmpty($this->input('description') === '', 'description', 'A description says something, or is null.'),
            'prices' => ItemFields::pricesOnceEach($this->input('prices')),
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
            description: is_string($description) ? $description : null,
            donation: $this->validated('donation', InputDefault::of(self::class, 'donation')) === true,
        );
    }
}
