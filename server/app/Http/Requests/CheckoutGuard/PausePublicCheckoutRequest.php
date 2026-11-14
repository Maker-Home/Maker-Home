<?php

declare(strict_types=1);

namespace App\Http\Requests\CheckoutGuard;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of pausing public checkout (docs/design.md SEC-12, SEC-29): why.
 */
#[Describes('Why checkout is paused, as the admin writes it. It is kept with the pause and is not shown to the public.', field: 'reason')]
#[Example(['reason' => 'Declines from many addresses at once.'])]
final class PausePublicCheckoutRequest extends ApiRequest
{
    /**
     * The reason.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['reason' => ['required', 'string', 'min:1', 'max:500']];
    }

    /**
     * Why, as the admin wrote it.
     */
    public function reason(): string
    {
        return (string) $this->validated('reason');
    }
}
