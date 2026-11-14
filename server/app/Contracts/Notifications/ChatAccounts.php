<?php

declare(strict_types=1);

namespace App\Contracts\Notifications;

use App\Enums\Notifications\TiedBy;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\ChatAccountTie;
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
     * never replaces a tie made by hand or by an import, and an import's tie never replaces one made by
     * hand: that tie is answered as it stands. An import's tie takes the account from another person who
     * holds it only by a match (R243), and the answer says so.
     *
     * @param  Person  $person  The person.
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  string  $account  The transport's own id for the account.
     * @param  TiedBy  $tiedBy  How it was found.
     * @return ChatAccountTie|Refusal The person's tie there now, and whether it was taken from another
     *                                person's match. A refusal with code `notFound` for a plugin that is not a chat
     *                                transport the system can use; `chatAccountTaken` when another person
     *                                holds the account there, which does not say who (R78);
     *                                `chatTransportWindingDown` for a transport being wound down, closing
     *                                or history only, or off after it was in use, which takes no new tie
     *                                (INT-15, R212).
     *
     * @throws RecordGone When the person was merged into another meanwhile.
     */
    public function tie(Person $person, InstalledPlugin $plugin, string $account, TiedBy $tiedBy): ChatAccountTie|Refusal;

    /**
     * Whether an admin untied the account from the person by hand at a transport, so that nothing but a
     * tie by hand ties it to them again.
     *
     * @param  Person  $person  The person.
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  string  $account  The account.
     */
    public function wasUntiedByHand(Person $person, int $pluginRecordId, string $account): bool;

    /**
     * Untie the person's matches at every transport, as when the address they were found by changes; a
     * tie by hand or by an import stays, and nothing is recorded as untied by hand.
     *
     * @param  Person  $person  The person.
     * @return int How many matches were untied.
     */
    public function untieMatches(Person $person): int;

    /**
     * Untie the person's ties to an account that an import made, at every transport, as when the link of
     * the source's record that tied it is undone (MIG-3, R253); a tie by hand or a match stays, and
     * nothing is recorded as untied by hand, so the import may tie the account to the right person.
     *
     * @param  Person  $person  The person.
     * @param  string  $account  The transport's own id for the account.
     * @return int How many ties were untied.
     */
    public function untieImported(Person $person, string $account): int;

    /**
     * Untie the person's account at a transport by hand: the match by email never ties that account to
     * them again, until it is tied to them by hand.
     *
     * @param  Person  $person  The person.
     * @param  InstalledPlugin  $plugin  The transport.
     * @return bool Whether one was tied there.
     */
    public function untie(Person $person, InstalledPlugin $plugin): bool;
}
