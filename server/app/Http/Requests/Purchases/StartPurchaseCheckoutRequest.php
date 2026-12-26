<?php

declare(strict_types=1);

namespace App\Http\Requests\Purchases;

use App\Http\Requests\ApiRequest;
use App\Http\Requests\Checkouts\StartCheckoutRequest;
use App\Http\Requests\Ledger\ExpectedTotalField;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;
use App\Support\Memberships\Money;

/**
 * The input of starting a checkout of a purchase (PAY-2, PAY-16, PAY-24, SEC-12): the
 * purchase's secret, the plugin, the total the caller was shown, whether to save the method entered, a
 * redirect's two addresses and its state, and the answer to the checkout guard's challenge, the last four as
 * starting a checkout of invoices takes them.
 */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yE', 'pluginId' => 'Pm3xR7cV', 'saveMethod' => false, 'expectedTotal' => ['amount' => 4500, 'currency' => 'USD']])]
#[Describes('The secret the purchase was made with, which is its credential: its id alone is none.', field: 'secret')]
#[Describes('The payment plugin to pay through, one of those listPaymentPlugins gives.', field: 'pluginId')]
#[Describes('Whether the card entered is saved, to be charged later: only for a buyer signed in with no saved method, and a purchase that does not save it already. Left out, it is not saved.', field: 'saveMethod')]
#[NamedInput('redirect', 'checkoutRedirectInput')]
#[Describes('The two addresses a payer sent away comes back to and the value that names the checkout on the way back. A plugin that sends the payer to its company\'s own page needs them, and its checkout is refused without them. A plugin that shows its own fields is given them too where they are sent, since its company\'s script may send the whole page away and bring the payer back.', field: 'redirect')]
#[Describes('Where the payer comes back after going through with it: exactly an address a registered client holds.', field: 'redirect.returnUrl')]
#[Describes('Where the payer comes back after turning back: exactly an address a registered client holds.', field: 'redirect.cancelUrl')]
#[Describes('The value that names the checkout on the way back from the payment company\'s page, 16 to 200 letters, digits, dashes and underscores.', field: 'redirect.state')]
#[Describes('The answer to the challenge checkoutState gave: the challenge\'s id, a full stop, and the response. Demanded of a caller who is nobody while a challenge plugin is on, as the organization\'s challengeRequired says.', field: 'challengeAnswer')]
#[Describes(StartPurchaseCheckoutRequest::EXPECTED_TOTAL_WORDS, field: ExpectedTotalField::FIELD)]
#[NamedInput(ExpectedTotalField::FIELD, ExpectedTotalField::SCHEMA)]
#[Describes(ExpectedTotalField::AMOUNT_WORDS, field: ExpectedTotalField::FIELD.'.amount')]
#[Describes(ExpectedTotalField::CURRENCY_WORDS, field: ExpectedTotalField::FIELD.'.currency')]
#[InputDefault('saveMethod', false)]
final class StartPurchaseCheckoutRequest extends ApiRequest
{
    /** What the contract says of the total the caller was shown. */
    public const string EXPECTED_TOTAL_WORDS = ExpectedTotalField::WORDS_BEFORE.'readPurchase, or the answer that opened the purchase, gave it as amountDue'.ExpectedTotalField::WORDS_AFTER;

    /**
     * The fields.
     *
     * @return array<string, list<mixed>>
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
            ...ExpectedTotalField::rules(true),
        ];
    }

    /**
     * The total the caller was shown, which every start sends.
     *
     * @throws \LogicException When it is missing, which the rules never let by.
     */
    public function expectedTotal(): Money
    {
        return ExpectedTotalField::of($this) ?? throw new \LogicException('expectedTotal is required.');
    }

    /** The purchase's secret. */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /** The plugin's id. */
    public function pluginId(): string
    {
        return (string) $this->validated('pluginId');
    }

    /** Whether the method entered is saved. */
    public function saveMethod(): bool
    {
        return $this->validated('saveMethod', InputDefault::of(self::class, 'saveMethod')) === true;
    }

    /** A redirect's return address; null where none is given. */
    public function returnUrl(): ?string
    {
        $value = $this->validated('redirect.returnUrl');

        return is_string($value) ? $value : null;
    }

    /** A redirect's cancel address; null where none is given. */
    public function cancelUrl(): ?string
    {
        $value = $this->validated('redirect.cancelUrl');

        return is_string($value) ? $value : null;
    }

    /** A redirect's state; null where none is given. */
    public function returnState(): ?string
    {
        $value = $this->validated('redirect.state');

        return is_string($value) ? $value : null;
    }

    /** The answer to the guard's challenge; null where none is sent. */
    public function challengeAnswer(): ?string
    {
        $value = $this->validated('challengeAnswer');

        return is_string($value) ? $value : null;
    }
}
