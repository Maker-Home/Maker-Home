<?php

declare(strict_types=1);

namespace App\Http\Requests\ChatAccounts;

use App\Http\Requests\ApiRequest;
use App\Support\Api\InputIdNames;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\JudgedAsPath;

/**
 * The input of tying a person to their account at a chat transport by hand (SLK-2): the
 * transport, and the transport's own id for the account. Whether the transport is a plugin that carries chat
 * is the operation's to answer, as not found.
 */
#[Example(['pluginId' => 'Pm3xR7cV', 'account' => 'U0SAMPLE42'])]
#[Describes('The message transport, a plugin that carries chat.', field: 'pluginId')]
#[Describes('The transport\'s own id for the person\'s account.', field: 'account')]
#[JudgedAsPath('pluginId')]
final class TieChatAccountRequest extends ApiRequest
{
    /** What a public id is. */
    private const string ID_PATTERN = 'regex:'.InputIdNames::ID_PATTERN;

    /**
     * The fields.
     *
     * @return array<string, list<string>>
     */
    #[\Override]
    public function rules(): array
    {
        return [
            'pluginId' => ['required', 'string', self::ID_PATTERN],
            'account' => ['required', 'string', 'min:1', 'max:200'],
        ];
    }

    /**
     * The transport's public id.
     */
    public function pluginId(): string
    {
        return (string) $this->validated('pluginId');
    }

    /**
     * The account, as sent.
     */
    public function account(): string
    {
        return (string) $this->validated('account');
    }
}
