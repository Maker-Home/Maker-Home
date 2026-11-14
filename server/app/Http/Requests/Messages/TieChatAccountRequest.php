<?php

declare(strict_types=1);

namespace App\Http\Requests\Messages;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;

/**
 * The input of tying a person to their account at a chat transport by hand (docs/design.md SLK-2): the
 * transport's own id for the account.
 */
#[Describes('The transport\'s own id for the person\'s account.', field: 'account')]
final class TieChatAccountRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return ['account' => ['required', 'string', 'min:1', 'max:200']];
    }

    /**
     * The account, as sent.
     */
    public function account(): string
    {
        return (string) $this->validated('account');
    }
}
