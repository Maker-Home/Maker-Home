<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ChatAccounts;

use App\Contracts\Notifications\ChatAccounts;
use App\Models\People\Person;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;

/**
 * Remove a person's account at a chat transport (SLK-2), untying it. Nothing is sent there to
 * them after, and the match by email never ties that account to them again; a tie of it by hand does.
 */
final readonly class RemoveChatAccount
{
    /**
     * @param  ChatAccounts  $chatAccounts  The chat accounts.
     */
    public function __construct(private ChatAccounts $chatAccounts) {}

    /**
     * Untie it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  InstalledPlugin  $pluginId  The transport the path named.
     * @return null|Refusal A refusal with code `notFound` when no account of theirs is tied there.
     */
    public function __invoke(Person $personId, InstalledPlugin $pluginId): ?Refusal
    {
        return $this->chatAccounts->unlink($personId, $pluginId) ? null : StandardRefusals::notFound();
    }
}
