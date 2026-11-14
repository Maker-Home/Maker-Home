<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages\SecondFactor;

use App\Http\Requests\SignInPages\PageRequest;
use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Validation\Validator;

/**
 * The address a client sends a signed-in person to when their role's powers have lapsed,
 * `/signIn/secondFactor/again` (docs/design.md SEC-21, R127): the client's id, the address to come back
 * to and the client's state, all three or none. With none the page is the one the step's own forms send
 * the browser back to, while the way back waits. Anything else in the address is refused, and the
 * browser is sent to the page that says a link does not work.
 */
final class AgainRequest extends PageRequest
{
    /** The shortest state a client may send. */
    public const int LEAST_STATE = 16;

    /** The longest state a client may send. */
    public const int GREATEST_STATE = 256;

    /**
     * The query's fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'client' => ['required_with:returnAddress,state', 'string', 'max:100'],
            'returnAddress' => ['required_with:client,state', 'string', 'max:2000'],
            'state' => ['required_with:client,returnAddress', 'string', 'min:'.self::LEAST_STATE, 'max:'.self::GREATEST_STATE],
        ];
    }

    /**
     * Refuse a field of the address the declaration does not name: Laravel's own refusal of an undeclared
     * field reads only a form's body.
     *
     * @return list<\Closure(Validator): void>
     */
    public function after(): array
    {
        return [function (Validator $validator): void {
            foreach (array_keys($this->query->all()) as $field) {
                if (! array_key_exists((string) $field, $this->rules())) {
                    $validator->errors()->add((string) $field, 'This page does not take that.');
                }
            }
        }];
    }

    /**
     * What the client sent, or null when the address carried no query.
     *
     * @return ?array{client: string, returnAddress: string, state: string}
     */
    public function sent(): ?array
    {
        $client = $this->validated('client');
        $address = $this->validated('returnAddress');
        $state = $this->validated('state');

        return is_string($client) && is_string($address) && is_string($state)
            ? ['client' => $client, 'returnAddress' => $address, 'state' => $state]
            : null;
    }

    /**
     * Where a refused query sends the browser: the page that says a link does not work.
     */
    #[\Override]
    protected function getRedirectUrl(): string
    {
        return SignInPagesAddresses::LINK_NOT_WORKING;
    }
}
