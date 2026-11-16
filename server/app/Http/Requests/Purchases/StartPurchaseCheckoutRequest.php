<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;

/**
 * The input of starting a checkout of a purchase (docs/design.md PAY-2, PAY-24, SEC-12): the purchase's
 * secret, the plugin, whether to save the method entered, a redirect's two addresses and its state, and the
 * answer to the checkout guard's challenge, the last four as starting a checkout of invoices takes them.
 */
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
#[Describes('The payment plugin to pay through, one of those listPaymentPlugins gives.', field: 'pluginId')]
#[Describes('Whether the card entered is saved, to be charged later: only for a buyer signed in with no saved method, and a purchase that does not save it already. Left out, it is not saved.', field: 'saveMethod')]
#[NamedInput('redirect', 'checkoutRedirectInput')]
#[Describes('The two addresses a payer sent away comes back to and the value that names the checkout on the way back. A plugin that sends the payer to its company\'s own page needs them, and its checkout is refused without them. A plugin that shows its own fields is given them too where they are sent, since its company\'s script may send the whole page away and bring the payer back.', field: 'redirect')]
#[Describes('Where the payer comes back after going through with it: exactly an address a registered client holds.', field: 'redirect.returnAddress')]
#[Describes('Where the payer comes back after turning back: exactly an address a registered client holds.', field: 'redirect.cancelAddress')]
#[Describes('The value that names the checkout on the way back from the payment company\'s page, 16 to 200 letters, digits, dashes and underscores.', field: 'redirect.state')]
#[Describes('The answer to the checkout guard\'s challenge: the challenge\'s id, a full stop, and the response. Sent only where checkoutState asks one.', field: 'challengeAnswer')]
#[InputDefault('saveMethod', false)]
final class StartPurchaseCheckoutRequest extends ApiRequest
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
            'secret' => ['required', 'string', 'max:'.PurchaseSecretRequest::SECRET_MAX_LENGTH],
            'pluginId' => ['required', 'string', StartCheckoutRequest::ID_PATTERN],
            'saveMethod' => ['sometimes', 'boolean:strict'],
            ...StartCheckoutRequest::returnRules(),
            'challengeAnswer' => ['sometimes', 'string', 'max:'.StartCheckoutRequest::CHALLENGE_MAX_LENGTH],
        ];
    }

    /**
     * The purchase's secret.
     */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /**
     * The plugin's id.
     */
    public function pluginId(): string
    {
        return (string) $this->validated('pluginId');
    }

    /**
     * Whether the method entered is saved.
     */
    public function saveMethod(): bool
    {
        return $this->validated('saveMethod', InputDefault::of(self::class, 'saveMethod')) === true;
    }

    /**
     * A redirect's return address; null where none is given.
     */
    public function returnAddress(): ?string
    {
        $value = $this->validated('redirect.returnAddress');

        return is_string($value) ? $value : null;
    }

    /**
     * A redirect's cancel address; null where none is given.
     */
    public function cancelAddress(): ?string
    {
        $value = $this->validated('redirect.cancelAddress');

        return is_string($value) ? $value : null;
    }

    /**
     * A redirect's state; null where none is given.
     */
    public function returnState(): ?string
    {
        $value = $this->validated('redirect.state');

        return is_string($value) ? $value : null;
    }

    /**
     * The answer to the guard's challenge; null where none is sent.
     */
    public function challengeAnswer(): ?string
    {
        $value = $this->validated('challengeAnswer');

        return is_string($value) ? $value : null;
    }
}
