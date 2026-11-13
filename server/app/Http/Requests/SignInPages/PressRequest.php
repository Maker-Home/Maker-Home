<?php

declare(strict_types=1);

namespace App\Http\Requests\SignInPages;

/**
 * The form of a page that asks only for a press (docs/design.md SEC-32): it sends nothing but the
 * forgery check's secret, so every other field is refused.
 */
final class PressRequest extends PageRequest
{
    /**
     * No fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [];
    }
}
