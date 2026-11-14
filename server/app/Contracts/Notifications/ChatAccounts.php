<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Enums\Notifications\TiedBy;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;

/**
 * People's accounts at chat transports (docs/design.md SLK-2, D149): one of a person's contact points,
 * at most one at each transport. A chat transport finds an account by matching the person's email
 * address and ties it, or an admin ties one by hand where none matches. Every write is one transaction,
 * joined to the caller's when one is open, and needs somebody known to be acting.
 */
interface ChatAccounts
{
    /**
     * Every chat account of the person, oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<ChatAccount>
     */
    public function of(Person $person): array;

    /**
     * Tie the person to their account at a chat transport, in place of the one tied there before. A match
     * never replaces a tie made by hand or by an import, which is answered as it stands; an import's tie
     * takes the account from another person who holds it only by a match (R243).
     *
     * @param  Person  $person  The person.
     * @param  InstalledProvider  $provider  The transport.
     * @param  string  $account  The transport's own id for the account.
     * @param  TiedBy  $tiedBy  How it was found.
     * @return ChatAccount|Refusal A refusal with code `notFound` for a provider that is not a chat
     *                             transport the system can use; `chatAccountTaken` when another person
     *                             holds the account there, which does not say who (R78);
     *                             `chatTransportWindingDown` for a transport being wound down, closing
     *                             or history only, or off after it was in use, which takes no new tie
     *                             (INT-15, R212).
     *
     * @throws RecordGone When the person was merged into another meanwhile.
     */
    public function tie(Person $person, InstalledProvider $provider, string $account, TiedBy $tiedBy): ChatAccount|Refusal;

    /**
     * Untie the person's account at a transport by hand: the match by email never ties that account to
     * them again, until it is tied to them by hand.
     *
     * @param  Person  $person  The person.
     * @param  InstalledProvider  $provider  The transport.
     * @return bool Whether one was tied there.
     */
    public function untie(Person $person, InstalledProvider $provider): bool;
}
