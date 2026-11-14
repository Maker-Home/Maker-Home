<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

use App\Enums\SignInPages\SecurityChange;

/**
 * The security pages' form that asks for an emailed link in place of the password in use (docs/design.md
 * SEC-59, SEC-16): the one change the link is to allow.
 */
final class SecurityLinkRequest extends PageRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        $changes = array_map(static fn (SecurityChange $change): string => $change->value, SecurityChange::cases());

        return ['change' => ['required', 'string', 'in:'.implode(',', $changes)]];
    }

    /**
     * The change the link allows.
     */
    public function change(): SecurityChange
    {
        return SecurityChange::from($this->text('change'));
    }

    /**
     * What a person is told for a change that is not one.
     *
     * @return array<string, string>
     */
    #[\Override]
    public function messages(): array
    {
        return [...parent::messages(), 'in' => 'This form does not take that.'];
    }
}
