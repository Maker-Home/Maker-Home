<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use App\Support\SignInPages\SignInPagesAddresses;
use Illuminate\Validation\Validator;

/**
 * The address a client sends a signed-in person to, `/signIn/security` (docs/design.md API-13, R37):
 * the client's id and the address to come back to, both optional. Anything else in the address is
 * refused, and the browser is sent to the page with neither.
 */
final class SecurityRequest extends PageRequest
{
    /**
     * The query's fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'client' => ['sometimes', 'string', 'max:100'],
            'returnAddress' => ['sometimes', 'string', 'max:2000'],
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
     * The client's id, or null.
     */
    public function client(): ?string
    {
        $value = $this->validated('client');

        return is_string($value) ? $value : null;
    }

    /**
     * The address to come back to, or null.
     */
    public function returnAddress(): ?string
    {
        $value = $this->validated('returnAddress');

        return is_string($value) ? $value : null;
    }

    /**
     * Where a refused query sends the browser: the page itself, with no query.
     */
    #[\Override]
    protected function getRedirectUrl(): string
    {
        return SignInPagesAddresses::SECURITY;
    }
}
