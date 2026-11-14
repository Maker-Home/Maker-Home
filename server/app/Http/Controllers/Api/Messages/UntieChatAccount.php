<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Messages;

use App\Contracts\Notifications\ChatAccounts;
use App\Models\People\Person;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * Untie a person's account at a chat transport (docs/design.md SLK-2, R206). Nothing is sent there to
 * them after, and the match by email never ties that account to them again; a tie of it by hand does.
 */
final readonly class UntieChatAccount
{
    /**
     * @param  ChatAccounts  $chatAccounts  The chat accounts.
     */
    public function __construct(private ChatAccounts $chatAccounts) {}

    /**
     * Untie it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  InstalledProvider  $providerId  The transport the path named.
     * @return null|Refusal A refusal with code `notFound` when no account of theirs is tied there.
     */
    public function __invoke(Person $personId, InstalledProvider $providerId): ?Refusal
    {
        return $this->chatAccounts->untie($personId, $providerId) ? null : StandardRefusals::notFound();
    }
}
