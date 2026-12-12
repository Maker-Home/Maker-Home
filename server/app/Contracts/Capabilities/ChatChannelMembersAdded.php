<?php

declare(strict_types=1);

namespace App\Contracts\Capabilities;

/**
 * What came of adding accounts to a chat channel (docs/design.md SLK-4): each account asked for is either added,
 * or one the outside system does not allow there.
 */
final readonly class ChatChannelMembersAdded
{
    /** The most accounts one call adds. */
    public const int MOST = 1000;

    /**
     * @param  list<string>  $added  The accounts now members, those that already were among them.
     * @param  list<string>  $notAllowed  The accounts the outside system does not allow there.
     *
     * @throws PluginNonsense When an item is not an account's address, or an account is in both lists or twice.
     */
    public function __construct(
        public array $added,
        public array $notAllowed,
    ) {
        if (! MessageDestination::isIdList($added) || ! MessageDestination::isIdList($notAllowed)) {
            throw new PluginNonsense('What came of an addition names accounts by their addresses.');
        }
        $all = [...$added, ...$notAllowed];
        if (count(array_unique($all)) !== count($all)) {
            throw new PluginNonsense('What came of an addition names each account once.');
        }
    }

    /**
     * Whether it answers exactly the accounts asked for.
     *
     * @param  list<string>  $accounts  The accounts asked for.
     */
    public function answers(array $accounts): bool
    {
        $answered = [...$this->added, ...$this->notAllowed];
        sort($answered);
        sort($accounts);

        return $answered === $accounts;
    }
}
