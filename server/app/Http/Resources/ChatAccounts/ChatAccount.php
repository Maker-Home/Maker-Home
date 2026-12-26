<?php

declare(strict_types=1);

namespace App\Http\Resources\ChatAccounts;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;

/**
 * A person's account at a chat transport, tied to them (SLK-2): the transport, and the account's own id
 * there. The person's record lists it among the ways to reach them.
 */
#[Example(['account' => 'U0SAMPLE42'])]
final readonly class ChatAccount
{
    /**
     * @param  Reference  $plugin  The message transport it is tied at, the body's `pluginId` of `tieChatAccount`.
     * @param  string  $account  The transport's own id for the account.
     */
    public function __construct(
        #[References('plugin')] public Reference $plugin,
        public string $account,
    ) {}
}
