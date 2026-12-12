<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * One page of the accounts that are members of a chat channel (docs/design.md SLK-4).
 */
final readonly class ChatChannelMemberPage
{
    /**
     * @param  list<string>  $accounts  The accounts' addresses, as a message to a person names them.
     * @param  ?string  $nextCursor  Where the next page starts; null on the last page.
     *
     * @throws PluginNonsense When an item is not an account's address, or the cursor is not one.
     */
    public function __construct(
        public array $accounts,
        public ?string $nextCursor,
    ) {
        if (! MessageDestination::isIdList($accounts)) {
            throw new PluginNonsense('A page of members holds a list of accounts\' addresses.');
        }
        if (! MessageDestination::isCursor($nextCursor)) {
            throw new PluginNonsense('A page\'s cursor is 1 to 1,000 printable characters with no space.');
        }
    }
}
