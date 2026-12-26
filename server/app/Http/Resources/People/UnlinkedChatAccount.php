<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\People\UnlinkedChatAccountView;

/**
 * An account an admin untied from the person by hand at a chat transport (SLK-2): the
 * match by email never ties it to them again, and tying the same account by hand (setPersonChatAccount) is
 * what clears it.
 */
#[Example(['account' => 'U0SAMPLE42'])]
final readonly class UnlinkedChatAccount
{
    /**
     * @param  Reference  $plugin  The message transport it was untied at, the path's `pluginId` of `setPersonChatAccount`.
     * @param  string  $account  The transport's own id for the account.
     */
    public function __construct(
        #[References('plugin')] public Reference $plugin,
        public string $account,
    ) {}

    /**
     * The answer for an account untied by hand.
     *
     * @param  UnlinkedChatAccountView  $untied  The account.
     */
    public static function of(UnlinkedChatAccountView $untied): self
    {
        return new self(Reference::byId($untied->pluginId, $untied->pluginName), $untied->account);
    }
}
