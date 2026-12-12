<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Http\Requests\Memberships\PlanFields;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\NamedInput;
use App\Support\Contract\NotARecord;
use App\Support\Contract\PartOf;
use App\Support\Memberships\Money;
use App\Support\Purchases\PurchaseReplacement;

/**
 * The input of starting to buy an item with a card entered (docs/design.md POR-20, PAY-18): the price
 * bought, the amount the giver chooses where the price has none, and, from a caller nobody signed in, the
 * name and email they type and the earlier purchase of the item this one replaces. A caller signed in
 * types neither, and buys as themselves. Whether the price is the item's and offered, and whether an amount
 * belongs with it, are the operation's to answer, with `unknownReference` and `invalidArgument`.
 */
#[Describes('The price bought, one of the item\'s own that is offered, as the item lists it, which says whether it is paid once or how often it recurs and its amount, if it has one. A price of another item, or one not offered, is refused with unknownReference.', field: 'itemPriceId')]
#[Describes('The amount the giver chooses for each term, a count of minor units of the organization\'s currency above nothing: given for a price with no amount, and only for one, or the call is refused with invalidArgument.', field: 'amount')]
#[Describes('The buyer\'s name, as they would have it on record. Sent by a caller nobody signed in, and refused from one signed in.', field: 'name')]
#[Describes('The address the receipt and every later message go to. Sent by a caller nobody signed in, and refused from one signed in.', field: 'email')]
#[NamedInput('replacementFor', 'replacementForInput')]
#[Describes('The earlier purchase of this item this one replaces, sent by a caller not signed in who started it: its id and the secret it was made with. It is canceled before this one is opened, and stays open where this one is refused. Another item\'s purchase is refused, and a wrong secret is answered as a purchase that does not exist. Refused from a caller signed in, whose own earlier purchases of the item are replaced. Left out, no other purchase is touched.', field: 'replacementFor')]
#[Describes('The earlier purchase\'s id.', field: 'replacementFor.purchaseId')]
#[Describes('The secret the earlier purchase was made with.', field: 'replacementFor.secret')]
#[Example(['itemPriceId' => 'Kq7mZx2NvR9tLb4WpY8sHd', 'amount' => 2500, 'name' => 'Example Person', 'email' => 'person@example.org'])]
#[PartOf('itemPriceId', 'itemId')]
#[NotARecord('replacementFor.purchaseId', 'The earlier purchase of a caller not signed in, which the operation finds by its id and its secret together, so that a wrong secret and an id of none are answered alike.')]
final class StartItemPurchaseRequest extends ApiRequest
{
    /** The fields a caller signed in never sends. */
    private const array TYPED = ['name', 'email', 'replacementFor'];

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'itemPriceId' => ['required', 'string', PlanFields::ID_PATTERN],
            'amount' => ['sometimes', 'integer:strict', 'min:1', 'max:'.Money::LARGEST],
            'name' => ['sometimes', 'string', 'min:1', 'max:200'],
            'email' => ['sometimes', 'string', 'email', 'max:254'],
            'replacementFor' => ['sometimes', 'array', 'min:1'],
            'replacementFor.purchaseId' => ['required_with:replacementFor', 'string', StartCheckoutRequest::ID_PATTERN],
            'replacementFor.secret' => ['required_with:replacementFor', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
        ];
    }

    /**
     * The public id of the price bought.
     */
    public function itemPriceId(): string
    {
        return (string) $this->validated('itemPriceId');
    }

    /**
     * The amount the giver chose; null where none was sent.
     */
    public function amount(): ?int
    {
        $amount = $this->validated('amount');

        return is_int($amount) ? $amount : null;
    }

    /**
     * The name typed; null where none was sent.
     */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /**
     * The email typed; null where none was sent.
     */
    public function email(): ?string
    {
        $email = $this->validated('email');

        return is_string($email) ? $email : null;
    }

    /**
     * The fields sent that a caller signed in never sends.
     *
     * @return list<string>
     */
    public function typedFields(): array
    {
        return array_values(array_filter(self::TYPED, fn (string $field): bool => array_key_exists($field, $this->validated())));
    }

    /**
     * The fields a caller nobody signed in left out, each with what to do.
     *
     * @return array<string, string>
     */
    public function missingFields(): array
    {
        $missing = [];
        foreach (['name', 'email'] as $field) {
            if (! is_string($this->validated($field))) {
                $missing[$field] = 'This is asked of a person who is not signed in.';
            }
        }

        return $missing;
    }

    /**
     * The earlier purchase this one replaces, as sent; null where none was.
     */
    public function replacementFor(): ?PurchaseReplacement
    {
        $id = $this->validated('replacementFor.purchaseId');
        $secret = $this->validated('replacementFor.secret');

        return is_string($id) && is_string($secret) ? new PurchaseReplacement($id, $secret) : null;
    }
}
