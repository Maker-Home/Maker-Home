<?php

declare(strict_types=1);

namespace App\Http\Requests\Checkouts;

use App\Contracts\Capabilities\PaymentCheckoutRequest;
use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\InputDefault;
use App\Support\Contract\NamedInput;

/**
 * The input of starting a checkout of invoices (PAY-2, PAY-24, PAY-25, SEC-12): the invoices to pay, the plugin, whether to save the method entered, and the two addresses
 * a payer sent away comes back to and the state that names the checkout on the way back, given together as
 * one object: always for a plugin that sends the payer to its company's own page, and for any other where
 * the client gives them. The answer to the checkout guard's challenge is sent where one is asked.
 */
#[Example(['invoiceIds' => ['Ug3wK7bN'], 'pluginId' => 'Pm3xR7cV', 'saveMethod' => true])]
#[Describes('The invoices to pay, each of one payer: the caller\'s own, or one the caller\'s credential reaches.', field: 'invoiceIds')]
#[Describes('The payment plugin to pay through, one of those listPaymentPlugins gives.', field: 'pluginId')]
#[Describes('Whether the method entered is saved, to be charged later; where the caller reaches the invoices through a pay link, it replaces the saved one. Left out, it is not saved.', field: 'saveMethod')]
#[NamedInput('redirect', 'checkoutRedirectInput')]
#[Describes('The two addresses a payer sent away comes back to and the value that names the checkout on the way back. A plugin that sends the payer to its company\'s own page needs them, and its checkout is refused without them. A plugin that shows its own fields is given them too where they are sent, since its company\'s script may send the whole page away and bring the payer back.', field: 'redirect')]
#[Describes('Where the payer comes back after going through with it: exactly an address a registered client holds.', field: 'redirect.returnUrl')]
#[Describes('Where the payer comes back after turning back: exactly an address a registered client holds.', field: 'redirect.cancelUrl')]
#[Describes('The value that names the checkout on the way back from the payment company\'s page, 16 to 200 letters, digits, dashes and underscores.', field: 'redirect.state')]
#[Describes('The answer to the challenge checkoutState gave: the challenge\'s id, a full stop, and the response. Demanded of a caller who is nobody while a challenge plugin is on, as the organization\'s challengeRequired says.', field: 'challengeAnswer')]
#[InputDefault('saveMethod', false)]
final class StartCheckoutRequest extends ApiRequest
{
    /** The most invoices one checkout pays. */
    public const int MOST_INVOICES = 20;

    /** The rule an id keeps. */
    public const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /** The most characters an address has. */
    public const int URL_MAX_LENGTH = 2000;

    /** The most characters a challenge's answer has. */
    public const int CHALLENGE_MAX_LENGTH = 4000;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'invoiceIds' => ['required', 'list', 'min:1', 'max:'.self::MOST_INVOICES],
            'invoiceIds.*' => ['required', 'string', self::ID_PATTERN, 'distinct'],
            'pluginId' => ['required', 'string', self::ID_PATTERN],
            'saveMethod' => ['sometimes', 'boolean:strict'],
            ...self::returnRules(),
            'challengeAnswer' => ['sometimes', 'string', 'max:'.self::CHALLENGE_MAX_LENGTH],
        ];
    }

    /**
     * The rules of a redirect's two addresses and its state, given together as one object.
     *
     * @return array<string, list<string>>
     */
    public static function returnRules(): array
    {
        return [
            'redirect' => ['sometimes', 'array', 'min:1'],
            'redirect.returnUrl' => ['required_with:redirect', 'string', 'max:'.self::URL_MAX_LENGTH],
            'redirect.cancelUrl' => ['required_with:redirect', 'string', 'max:'.self::URL_MAX_LENGTH],
            'redirect.state' => ['required_with:redirect', 'string', 'regex:/^[A-Za-z0-9_-]{'.PaymentCheckoutRequest::STATE_MIN_LENGTH.','.PaymentCheckoutRequest::STATE_MAX_LENGTH.'}$/'],
        ];
    }

    /**
     * The invoices' ids, in the order given.
     *
     * @return list<string>
     */
    public function invoiceIds(): array
    {
        return array_values(array_map(static fn (mixed $id): string => is_string($id) ? $id : '', (array) $this->validated('invoiceIds')));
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
