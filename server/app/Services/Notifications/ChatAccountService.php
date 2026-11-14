<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderWork;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TiedBy;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Services\People\StandingPeople;
use App\Support\Api\StandardRefusals;
use App\Support\Audit\RecordGone;
use App\Support\Integrations\InstalledProvider;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * People's accounts at chat transports (docs/design.md SLK-2, D149, R78, INT-15). A transport is one
 * that declares it carries chat and has a record, which a provider an admin has never changed lacks; it
 * may be off, so an account can be tied before the transport is put in use, but one being wound down,
 * closing or history only, takes no new tie, since its ties are then about the past.
 *
 * An account belongs to one person: tying one that another person holds at the same transport is
 * refused, by hand and by a match alike, and a unique index holds the rule against two ties at once. A
 * tie holds the person's row first, so it never lands on a record a merge has just taken away (MEM-14).
 */
final readonly class ChatAccountService implements ChatAccounts
{
    /**
     * @param  ConnectionInterface  $database  The transaction each write runs in.
     * @param  StandingPeople  $standing  Holds the person tied, who must still stand.
     */
    public function __construct(
        private ConnectionInterface $database,
        private StandingPeople $standing,
    ) {}

    /**
     * Every chat account of the person, oldest first.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function of(Person $person): array
    {
        return array_values(ChatAccount::query()->where('person_id', $person->id)->orderBy('id')->get()->all());
    }

    /**
     * How many people have an account tied at one transport: while any has, the transport still has
     * something to serve and is not switched off (INT-15).
     *
     * @param  int  $providerRecordId  The transport's row key.
     */
    public function countAt(int $providerRecordId): int
    {
        return ChatAccount::query()->where('provider_id', $providerRecordId)->count();
    }

    /**
     * The person's account at one transport, by the row key of its record.
     *
     * @param  Person  $person  The person.
     * @param  int  $providerRecordId  The transport's row key.
     */
    public function at(Person $person, int $providerRecordId): ?ChatAccount
    {
        return ChatAccount::query()->where('person_id', $person->id)->where('provider_id', $providerRecordId)->first();
    }

    /**
     * Tie the person to their account at a chat transport.
     *
     * @param  Person  $person  The person.
     * @param  InstalledProvider  $provider  The transport.
     * @param  string  $account  The transport's own id for the account.
     * @param  TiedBy  $tiedBy  How it was found.
     *
     * @throws RecordGone When the person was merged into another meanwhile, which is answered as not found.
     */
    #[\Override]
    public function tie(Person $person, InstalledProvider $provider, string $account, TiedBy $tiedBy): ChatAccount|Refusal
    {
        $recordId = $provider->recordId;
        if ($recordId === null || ! MessageTransports::carries($provider, Channel::ChatDirectMessage)) {
            return StandardRefusals::notFound();
        }
        if ($provider->state->isHanded() && ! ProviderWork::New->allowedIn($provider->state)) {
            return new Refusal(RefusalCode::Unavailable, "The {$provider->name()} provider is being wound down and takes no new chat account.", "A transport that is {$provider->state->value} takes on nothing new (INT-15), and a tie is new work.");
        }

        return $this->database->transaction(function () use ($person, $recordId, $account, $tiedBy): ChatAccount|Refusal {
            $this->standing->hold($person);
            $holder = ChatAccount::query()->where('provider_id', $recordId)->where('account', $account)->lockForUpdate()->first();
            if ($holder !== null && $holder->person_id !== $person->id) {
                return new Refusal(RefusalCode::ChatAccountTaken, 'That chat account is tied to someone else.', 'A chat account belongs to one person, and this one is tied to another person at this transport.');
            }
            $tied = ChatAccount::query()->where('person_id', $person->id)->where('provider_id', $recordId)->lockForUpdate()->first()
                ?? new ChatAccount(['person_id' => $person->id, 'provider_id' => $recordId]);
            $tied->fill(['account' => $account, 'tied_by' => $tiedBy]);
            if ($tied->isDirty()) {
                $tied->save();
            }

            return $tied;
        });
    }

    /**
     * Untie the person's account at a transport.
     *
     * @param  Person  $person  The person.
     * @param  InstalledProvider  $provider  The transport.
     */
    #[\Override]
    public function untie(Person $person, InstalledProvider $provider): bool
    {
        if ($provider->recordId === null) {
            return false;
        }

        return $this->database->transaction(function () use ($person, $provider): bool {
            $tied = ChatAccount::query()->where('person_id', $person->id)->where('provider_id', $provider->recordId)->lockForUpdate()->first();
            $tied?->delete();

            return $tied !== null;
        });
    }

    /**
     * Move the merged person's accounts to the person kept, inside the merge's transaction. An account at
     * a transport where the kept person has one already says twice what that one says, and is removed.
     *
     * @param  PersonMerge  $merge  The merge.
     */
    public function moveForMerge(PersonMerge $merge): void
    {
        foreach ($this->of($merge->from) as $account) {
            if ($this->at($merge->to, $account->provider_id) !== null) {
                $account->delete();

                continue;
            }
            $account->person_id = $merge->to->id;
            $account->save();
        }
    }
}
