<?php

declare(strict_types=1);

namespace App\Http\Requests\Checkouts;

use App\Contracts\Capabilities\PaymentCheckoutCompletion;
use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Settings\AnyValue;

/**
 * The input of completing a checkout (PAY-1, PAY-2): the
 * checkout's secret, which is its credential, and what the payer's entry gave, passed on unread: for a
 * plugin's own fields, the object its script's `submit()` answered; for a payer sent away, the query they
 * came back with. The entry is the plugin's own, so whatever lies inside it is not a field of the request.
 */
#[Example(['secret' => 'pK7xQ2mW9zR4tB8nD1vC6hJ3sF5gL0yE', 'entry' => ['paymentToken' => 'tok_sample_4242']])]
#[Describes('The secret the checkout was started with, which is its credential: its id alone is none.', field: 'secret')]
#[Describes('What the payer\'s entry gave, as the plugin\'s own script answered it or as the payer came back with it, passed on unread. It never holds a card\'s number: card details are typed only into the payment company\'s own fields.', field: 'entry')]
final class CompleteCheckoutRequest extends ApiRequest
{
    /** The most characters a secret has. */
    public const int SECRET_MAX_LENGTH = 200;

    /** The field that holds the payer's entry. */
    private const string ENTRY = 'entry';

    /**
     * The fields: the entry's shape is the plugin's own, and is held to what an entry may hold by
     * {@see PaymentCheckoutCompletion::refusalOfEntry()}.
     *
     * @return array<string, list<mixed>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'secret' => ['required', 'string', 'max:'.self::SECRET_MAX_LENGTH],
            self::ENTRY => ['required', new AnyValue],
        ];
    }

    /** The checkout's secret. */
    public function secret(): string
    {
        return (string) $this->validated('secret');
    }

    /**
     * What the payer's entry gave, as it came; null for an entry that is not an object of values.
     *
     * @return ?array<array-key, mixed>
     */
    public function entry(): ?array
    {
        $entry = $this->validated(self::ENTRY);

        return is_array($entry) && ($entry === [] || ! array_is_list($entry)) ? $entry : null;
    }

    /**
     * The field that holds the payer's entry, whose values may be blank.
     *
     * @return list<string>
     */
    #[\Override]
    protected function ownValues(): array
    {
        return [self::ENTRY];
    }

    /**
     * Whether an input key is one the rules declare; everything inside the entry is the plugin's own.
     *
     * @param  string  $inputKey  The key, in dot form.
     * @param  array<array-key, string>  $allowedKeys  The rules' keys.
     */
    #[\Override]
    protected function isKnownField(string $inputKey, array $allowedKeys): bool
    {
        return str_starts_with($inputKey, self::ENTRY.'.') || parent::isKnownField($inputKey, $allowedKeys);
    }
}
