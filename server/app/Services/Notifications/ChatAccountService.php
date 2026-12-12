<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\NamedLock;
use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\LinkedBy;
use App\Models\Integrations\PluginRecord;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\UnlinkedChatAccount;
use App\Models\People\Person;
use App\Services\People\UnmergedPeople;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Notifications\ChatAccountLink;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * People's accounts at chat transports (docs/design.md SLK-2, D149, R78, R206, R212, R243, INT-15). A
 * transport is one that declares it carries chat and has a record, which a plugin an admin has never
 * changed lacks. One that is off takes a tie only while it was never in use, which its record tells: no
 * manifest was ever accepted for it, so an account can be tied before the transport is first enabled.
 * One that was on and is now off takes no new tie; that is refused with code `chatTransportOff`.
 * The ties it has stay, and work again once it is on.
 *
 * An account belongs to one person. What a tie may replace is decided here, under the locks, and
 * nowhere else: a tie holds the person's row first, so it never lands on a record a merge has just
 * taken away (MEM-14), then a named lock on the account at the transport, so two ties of one account
 * take turns and the second finds the first's holder, and the unique index behind them refuses whatever
 * gets past. A match never replaces a tie made by hand or by an import, and an import's tie never
 * replaces one made by hand: the person's tie is answered as it stands. An account another person holds
 * is refused (`chatAccountTaken`), with two exceptions where the holder has it only by a match: an
 * import's tie takes it from them (R243), and so does a match asked for the person who signs in with the
 * address both were found by; the answer says when it did. Each change writes an audit entry on its own
 * person's record, in one transaction. An account an admin untied by hand is kept as such, and no match
 * or import ties it to that person again; a tie of it by hand clears that.
 */
final readonly class ChatAccountService implements ChatAccounts
{
    /** The front of the named lock on an account at a transport, before the transport's row key and the account. */
    private const string LOCK_PREFIX = 'notifications.chatAccount:';

    /** How long a tie waits for another tie of the same account. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each write runs in. Its default connection is asked at each call.
     * @param  UnmergedPeople  $standing  Holds the person tied, who must still stand.
     * @param  NamedLock  $locks  Holds an account at a transport while it is tied.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private UnmergedPeople $standing,
        private NamedLock $locks,
    ) {}

    /**
     * Every chat account of the person, oldest first.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function getAccounts(Person $person): array
    {
        return array_values(ChatAccount::query()->where('person_id', $person->id)->orderBy('id')->get()->all());
    }

    /**
     * Every chat account of each of some people, oldest first, in one read.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<ChatAccount>> By the people's row keys; a person with none is not there.
     */
    public function ofEach(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $accounts = [];
        foreach (ChatAccount::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))->orderBy('id')->get() as $account) {
            $accounts[$account->person_id][] = $account;
        }

        return $accounts;
    }

    /**
     * The person's account at one transport, by the row key of its record.
     *
     * @param  Person  $person  The person.
     * @param  int  $pluginRecordId  The transport's row key.
     */
    public function at(Person $person, int $pluginRecordId): ?ChatAccount
    {
        return ChatAccount::query()->where('person_id', $person->id)->where('plugin_id', $pluginRecordId)->first();
    }

    /**
     * Tie the person to their account at a chat transport.
     *
     * @param  Person  $person  The person.
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  string  $account  The transport's own id for the account.
     * @param  LinkedBy  $linkedBy  How it was found.
     * @return ChatAccountLink|Refusal The person's tie there, and whether it was taken from another; for a
     *                                 match where the person's tie was made by hand or by an import, or an
     *                                 import's where it was made by hand, that tie, unchanged. A refusal
     *                                 with code `notFound`, `chatAccountTaken` or `chatTransportOff`,
     *                                 as the contract says.
     *
     * @throws RecordGone When the person was merged into another meanwhile, which is answered as not found.
     */
    #[\Override]
    public function link(Person $person, InstalledPlugin $plugin, string $account, LinkedBy $linkedBy): ChatAccountLink|Refusal
    {
        return $this->write($person, $plugin, $account, $linkedBy, false);
    }

    /**
     * Tie an account found by email as a match. Where the person signs in with the address it was found
     * by, it takes the account from another person who holds it by a match (R78).
     *
     * @param  Person  $person  The person.
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  string  $account  The account found.
     * @param  bool  $signsInWithAddress  Whether the person signs in with the address it was found by.
     * @return ChatAccountLink|Refusal As {@see link()}.
     *
     * @throws RecordGone When the person was merged into another meanwhile.
     */
    public function tieMatch(Person $person, InstalledPlugin $plugin, string $account, bool $signsInWithAddress): ChatAccountLink|Refusal
    {
        return $this->write($person, $plugin, $account, LinkedBy::Match, $signsInWithAddress);
    }

    /**
     * Whether a chat transport takes a new tie: one that is on, or one that is off and was
     * never in use, which no manifest kept on its record tells (INT-15, R212). The one answer, for
     * the tie and for the list of chat transports alike. Whether the transport's code fits its contract
     * does not count: a tie calls nothing at the transport, and is in place once the code is put right.
     *
     * @param  InstalledPlugin  $plugin  The transport, with a record.
     */
    public function takesTies(InstalledPlugin $plugin): bool
    {
        if ($plugin->state === PluginState::InUse) {
            return true;
        }

        return $plugin->recordId !== null && ! PluginRecord::query()->whereKey($plugin->recordId)->whereNotNull('manifest_hash')->exists();
    }

    /**
     * Whether an admin untied the account from the person by hand at a transport.
     *
     * @param  Person  $person  The person.
     * @param  int  $pluginRecordId  The transport's row key.
     * @param  string  $account  The account.
     */
    #[\Override]
    public function wasUnlinkedManually(Person $person, int $pluginRecordId, string $account): bool
    {
        return UnlinkedChatAccount::query()->where('person_id', $person->id)->where('plugin_id', $pluginRecordId)->where('account', $account)->exists();
    }

    /**
     * Untie the person's match at a transport, as the system does when the address it was found by is
     * taken back; a tie by hand or by an import stays. Nothing is recorded as untied by hand.
     *
     * @param  Person  $person  The person.
     * @param  int  $pluginRecordId  The transport's row key.
     * @return bool Whether a match was untied.
     */
    public function untieMatch(Person $person, int $pluginRecordId): bool
    {
        return $this->connections->connection()->transaction(function () use ($person, $pluginRecordId): bool {
            $tied = ChatAccount::query()->where('person_id', $person->id)->where('plugin_id', $pluginRecordId)->lockForUpdate()->first();
            if ($tied === null || $tied->linked_by !== LinkedBy::Match) {
                return false;
            }
            $tied->delete();

            return true;
        });
    }

    /**
     * The one writer of a tie: what it may replace is decided here, under the row locks.
     *
     * @param  Person  $person  The person.
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  string  $account  The account.
     * @param  LinkedBy  $linkedBy  How it was found.
     * @param  bool  $overAnotherMatch  For a match: whether it takes the account from another's match.
     *
     * @throws RecordGone When the person was merged into another meanwhile.
     */
    private function write(Person $person, InstalledPlugin $plugin, string $account, LinkedBy $linkedBy, bool $overAnotherMatch): ChatAccountLink|Refusal
    {
        $recordId = $plugin->recordId;
        if ($recordId === null || ! MessageTransports::carries($plugin, Channel::ChatDirectMessage)) {
            return StandardRefusals::notFound();
        }
        if (! $this->takesTies($plugin)) {
            return new Refusal(RefusalCode::ChatTransportOff, "The {$plugin->name()} plugin is off, so it takes no new chat account.", 'A transport that is off after it was on is handed nothing (INT-15, R212), and a tie is new work.');
        }

        return $this->connections->connection()->transaction(function () use ($person, $recordId, $account, $linkedBy, $overAnotherMatch): ChatAccountLink|Refusal {
            $this->standing->hold($person);
            if (! $this->locks->acquireForTransaction(self::LOCK_PREFIX.$recordId.':'.$account, self::LOCK_WAIT_SECONDS, $this->connections->connection())) {
                throw new \RuntimeException('Another tie of this chat account did not finish in time.');
            }
            $holder = ChatAccount::query()->where('plugin_id', $recordId)->where('account', $account)->lockForUpdate()->first();
            $tied = ChatAccount::query()->where('person_id', $person->id)->where('plugin_id', $recordId)->lockForUpdate()->first();
            if ($tied !== null && $tied->account !== $account && ! $linkedBy->mayReplace($tied->linked_by)) {
                // A tie by hand, or by an import for a match, made while this one was on its way is kept.
                return new ChatAccountLink($tied, false);
            }
            $took = false;
            if ($holder !== null && $holder->person_id !== $person->id) {
                $takes = $holder->linked_by === LinkedBy::Match && ($linkedBy === LinkedBy::Import || ($linkedBy === LinkedBy::Match && $overAnotherMatch));
                if (! $takes) {
                    return new Refusal(RefusalCode::ChatAccountTaken, 'That chat account is linked to someone else.', 'A chat account belongs to one person, and this one is tied to another person at this transport.');
                }
                $holder->delete();
                $took = true;
            }
            if ($linkedBy === LinkedBy::Hand) {
                foreach (UnlinkedChatAccount::query()->where('person_id', $person->id)->where('plugin_id', $recordId)->where('account', $account)->lockForUpdate()->get() as $untied) {
                    $untied->delete();
                }
            }
            $tied ??= new ChatAccount(['person_id' => $person->id, 'plugin_id' => $recordId]);
            $tied->fill(['account' => $account, 'linked_by' => $tied->exists && $tied->account === $account && ! $linkedBy->mayReplace($tied->linked_by) ? $tied->linked_by : $linkedBy]);
            if ($tied->isDirty()) {
                $tied->save();
            }

            return new ChatAccountLink($tied, $took);
        });
    }

    /**
     * Untie the person's matches at every transport, as when an import changes the address they were
     * found by, so the run asks by the new one; a tie by hand or by an import stays (R242).
     *
     * @param  Person  $person  The person.
     * @return int How many matches were untied.
     */
    #[\Override]
    public function unlinkMatches(Person $person): int
    {
        return $this->connections->connection()->transaction(function () use ($person): int {
            $untied = 0;
            foreach (ChatAccount::query()->where('person_id', $person->id)->where('linked_by', LinkedBy::Match->value)->orderBy('id')->lockForUpdate()->get() as $match) {
                $match->delete();
                $untied++;
            }

            return $untied;
        });
    }

    /**
     * Untie the person's ties to an account that an import made, at every transport; a tie by hand or a
     * match stays, and nothing is recorded as untied by hand.
     *
     * @param  Person  $person  The person.
     * @param  string  $account  The account.
     */
    #[\Override]
    public function unlinkImported(Person $person, string $account): int
    {
        return $this->connections->connection()->transaction(function () use ($person, $account): int {
            $untied = 0;
            foreach (ChatAccount::query()->where('person_id', $person->id)->where('account', $account)->where('linked_by', LinkedBy::Import->value)->orderBy('id')->lockForUpdate()->get() as $tie) {
                $tie->delete();
                $untied++;
            }

            return $untied;
        });
    }

    /**
     * Untie the person's account at a transport by hand, and keep that it was untied, so no match ties it
     * to them again.
     *
     * @param  Person  $person  The person.
     * @param  InstalledPlugin  $plugin  The transport.
     */
    #[\Override]
    public function unlink(Person $person, InstalledPlugin $plugin): bool
    {
        $recordId = $plugin->recordId;
        if ($recordId === null) {
            return false;
        }

        return $this->connections->connection()->transaction(function () use ($person, $recordId): bool {
            $tied = ChatAccount::query()->where('person_id', $person->id)->where('plugin_id', $recordId)->lockForUpdate()->first();
            if ($tied === null) {
                return false;
            }
            $tied->delete();
            if (! $this->wasUnlinkedManually($person, $recordId, $tied->account)) {
                (new UnlinkedChatAccount(['person_id' => $person->id, 'plugin_id' => $recordId, 'account' => $tied->account]))->save();
            }

            return true;
        });
    }

    /**
     * Move the merged person's accounts, and the accounts untied from them by hand, to the person kept,
     * inside the merge's transaction. Where both hold an account at a transport, the person kept keeps
     * the one tied by hand, then the one an import tied, then the match, and the other is removed; where
     * both were tied the same way, the kept person's own stays. An untied mark is removed where the
     * person kept has untied that account too, or now holds it, since it would stand against their own
     * account.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveForMerge(PersonMerge $merge): void
    {
        foreach ($this->getAccounts($merge->from) as $account) {
            $kept = $this->at($merge->to, $account->plugin_id);
            if ($kept !== null && ! $account->linked_by->outranks($kept->linked_by)) {
                $account->delete();

                continue;
            }
            $kept?->delete();
            $account->person_id = $merge->to->id;
            $account->save();
        }
        foreach (UnlinkedChatAccount::query()->where('person_id', $merge->from->id)->orderBy('id')->get() as $untied) {
            if ($this->wasUnlinkedManually($merge->to, $untied->plugin_id, $untied->account)) {
                $untied->delete();

                continue;
            }
            $untied->person_id = $merge->to->id;
            $untied->save();
        }
        foreach (UnlinkedChatAccount::query()->where('person_id', $merge->to->id)->orderBy('id')->get() as $untied) {
            if ($this->at($merge->to, $untied->plugin_id)?->account === $untied->account) {
                $untied->delete();
            }
        }
    }
}
