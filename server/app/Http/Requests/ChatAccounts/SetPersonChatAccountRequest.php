<?php

declare(strict_types=1);

namespace App\Http\Requests\ChatAccounts;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;

/**
 * The input of setting a person's account at a chat transport by hand (SLK-2): the transport's own id for
 * the account. The transport is the path's.
 */
#[Example(['account' => 'U0SAMPLE42'])]
#[Describes('The transport\'s own id for the person\'s account.', field: 'account')]
final class SetPersonChatAccountRequest extends ApiRequest
{
    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'account' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The account, as sent.
     */
    public function account(): string
    {
        return (string) $this->validated('account');
    }
}
