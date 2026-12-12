<?php

declare(strict_types=1);

namespace App\Support\People;

use App\Support\PublicId;

/**
 * An account an admin untied from a person by hand at a chat transport (docs/design.md SLK-2), as the
 * people part reads it for the person's record: no match ties it to them again, and only a tie by hand
 * clears that.
 */
final readonly class UnlinkedChatAccountView
{
    /**
     * @param  PublicId  $pluginId  The chat transport.
     * @param  string  $pluginName  Its name.
     * @param  string  $account  The transport's own id for the account.
     */
    public function __construct(
        public PublicId $pluginId,
        public string $pluginName,
        public string $account,
    ) {}
}
