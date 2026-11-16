<?php

declare(strict_types=1);

namespace App\Http\Requests\Checkouts;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\NamedInput;

/**
 * The input of starting a checkout that saves a payment method and charges nothing (docs/design.md PAY-9,
 * PAY-46): the plugin, and the two addresses a payer sent away comes back to and the state that names the
 * checkout on the way back, which are given together: always for a plugin that sends the payer to its
 * company's own page, and for any other where the client gives them.
 */
#[Describes('The payment plugin to save the method at, one of those listPaymentPlugins gives that saves a method.', field: 'pluginId')]
#[NamedInput('redirect', 'checkoutRedirectInput')]
#[Describes('The two addresses a payer sent away comes back to and the value that names the checkout on the way back. A plugin that sends the payer to its company\'s own page needs them, and its checkout is refused without them. A plugin that shows its own fields is given them too where they are sent, since its company\'s script may send the whole page away and bring the payer back.', field: 'redirect')]
#[Describes('Where the payer comes back after going through with it: exactly an address a registered client holds.', field: 'redirect.returnAddress')]
#[Describes('Where the payer comes back after turning back: exactly an address a registered client holds.', field: 'redirect.cancelAddress')]
#[Describes('The value that names the checkout on the way back from the payment company\'s page, 16 to 200 letters, digits, dashes and underscores.', field: 'redirect.state')]
#[Describes('The answer to the checkout guard\'s challenge: the challenge\'s id, a full stop, and the response. Sent only where checkoutState asks one.', field: 'challengeAnswer')]
final class SaveMethodCheckoutRequest extends ApiRequest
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
            'pluginId' => ['required', 'string', StartCheckoutRequest::ID_PATTERN],
            ...StartCheckoutRequest::returnRules(),
            'challengeAnswer' => ['sometimes', 'string', 'max:'.StartCheckoutRequest::CHALLENGE_MAX_LENGTH],
        ];
    }

    /**
     * The plugin's id.
     */
    public function pluginId(): string
    {
        return (string) $this->validated('pluginId');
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
