<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use Illuminate\Validation\Validator;

/**
 * The input of choosing what an address is sent (docs/design.md MSG-5): the lists it is to be sent, of
 * those shown to it, every other shown list left; or that it leaves every list.
 */
#[Describes('The ids of the lists the address is to be sent, each one of the lists shown to it; each other list shown to it is left. A list not shown to it is refused with unknownReference.', field: 'subscribed')]
#[Describes('True to leave every list, a computed list\'s included, for good until the address\'s owner chooses one again; then no list is named.', field: 'unsubscribedFromEveryList', checkedBeyondRules: true)]
#[InputDefault('unsubscribedFromEveryList', false)]
#[Example(['subscribed' => ['Sample0MailingList0Id00'], 'unsubscribedFromEveryList' => false])]
final class ChangeAddressSubscriptionsRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'subscribed' => ['present', 'list', 'max:'.MailingListFields::MOST_LISTS],
            'subscribed.*' => ['string', 'distinct', MailingListFields::ID_PATTERN],
            'unsubscribedFromEveryList' => ['sometimes', 'boolean:strict'],
        ];
    }

    /**
     * The check the rules cannot state: leaving every list names none.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        $everyList = $this->input('unsubscribedFromEveryList');
        $subscribed = $this->input('subscribed');

        return [
            'unsubscribedFromEveryList' => static function (Validator $validator) use ($everyList, $subscribed): void {
                if ($everyList === true && is_array($subscribed) && $subscribed !== []) {
                    $validator->errors()->add('unsubscribedFromEveryList', 'Leaving every list names no list to be sent.');
                }
            },
        ];
    }

    /**
     * The ids of the lists to be sent.
     *
     * @return list<string>
     */
    public function subscribed(): array
    {
        $subscribed = $this->validated('subscribed');

        return array_values(array_map('strval', is_array($subscribed) ? $subscribed : []));
    }

    /**
     * Whether every list is left.
     */
    public function everyListLeft(): bool
    {
        return $this->validated('unsubscribedFromEveryList', InputDefault::of(self::class, 'unsubscribedFromEveryList')) === true;
    }
}
