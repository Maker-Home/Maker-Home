<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\RetiredFilter;
use App\Support\Contract\QueryBoolean;

/**
 * The field that says which mailing lists the list keeps (docs/design.md MSG-3, ADM-1): only the lists that
 * take a sign-up from the public, or only those that do not, if wanted, as the list and a list's place in it
 * both read it.
 */
trait MailingListListFields
{
    /**
     * The rule of the filter.
     *
     * @return array<string, list<mixed>>
     */
    protected function listRules(): array
    {
        return [
            'takesSignUps' => ['sometimes', new QueryBoolean],
            ...RetiredFilter::rules(),
        ];
    }

    /**
     * Only the lists that take a sign-up, or only those that do not; null for both.
     */
    public function takesSignUps(): ?bool
    {
        $value = $this->validated('takesSignUps');

        return match (true) {
            $value === true || $value === 'true' => true,
            $value === false || $value === 'false' => false,
            default => null,
        };
    }

    /**
     * Whether the retired lists alone are asked for, which only a caller who reads every list may ask; false
     * for those not retired.
     */
    public function retired(): bool
    {
        return RetiredFilter::of($this);
    }
}
