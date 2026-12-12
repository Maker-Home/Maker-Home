<?php

declare(strict_types=1);

namespace App\Support\Notifications;

use App\Models\Notifications\ChatAccount;

/**
 * What a tie of a chat account came to (docs/design.md SLK-2, R243, R138): the person's tie at the
 * transport as it stands after the call, and whether the call ended another person's tie to get it. A
 * match the call was not let replace is answered as it stands, so the account it carries can differ
 * from the one asked for.
 */
final readonly class ChatAccountLink
{
    /**
     * @param  ChatAccount  $chatAccount  The person's tie at the transport now.
     * @param  bool  $tookFromAnother  Whether another person held the account by a match, and lost it to this tie.
     */
    public function __construct(
        public ChatAccount $chatAccount,
        public bool $tookFromAnother,
    ) {}
}
