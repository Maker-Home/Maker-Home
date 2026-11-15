<?php

declare(strict_types=1);

namespace App\Http\Requests\MailingLists;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of a person choosing one mailing list, or leaving it (docs/design.md MSG-5).
 */
#[Describes('True for the person\'s address to be sent the list, false to leave it.', field: 'subscribed')]
#[Example(['subscribed' => true])]
final class ChangePersonSubscriptionRequest extends ApiRequest
{
    /**
     * The field.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['subscribed' => ['required', 'boolean:strict']];
    }

    /**
     * Whether the list is wanted.
     */
    public function wanted(): bool
    {
        return $this->validated('subscribed') === true;
    }
}
