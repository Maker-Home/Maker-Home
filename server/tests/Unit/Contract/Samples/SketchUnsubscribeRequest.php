<?php

declare(strict_types=1);

namespace Tests\Unit\Contract\Samples;

use App\Support\Api\FormBodyRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\InQuery;

/**
 * The input of a one-click unsubscribe from sketches: the form a mail application sends, and the secret
 * of the link in the query.
 */
#[InQuery('secret')]
#[Describes('The secret of the link the message carried.', field: 'secret')]
#[Describes('What the mail application asks: always `One-Click`.', field: 'List-Unsubscribe')]
final class SketchUnsubscribeRequest extends FormBodyRequest
{
    /**
     * The secret, and the one field of the form.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['secret' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,64}$/'], 'List-Unsubscribe' => ['required', 'string', 'in:One-Click']];
    }
}
