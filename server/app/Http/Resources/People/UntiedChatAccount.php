<?php

declare(strict_types=1);

namespace App\Http\Resources\People;

use App\Support\People\UntiedChatAccountView;
use App\Support\PublicId;

/**
 * An account an admin untied from the person by hand at a chat transport (docs/design.md SLK-2): the
 * match by email never ties it to them again, and tying the same account by hand (tieChatAccount) is
 * what clears it.
 */
final readonly class UntiedChatAccount
{
    /**
     * @param  PublicId  $providerId  The message transport it was untied at, the path's `providerId` of `tieChatAccount`.
     * @param  string  $account  The transport's own id for the account.
     */
    public function __construct(
        public PublicId $providerId,
        public string $account,
    ) {}

    /**
     * The answer for an account untied by hand.
     *
     * @param  UntiedChatAccountView  $untied  The account.
     */
    public static function of(UntiedChatAccountView $untied): self
    {
        return new self($untied->providerId, $untied->account);
    }
}
