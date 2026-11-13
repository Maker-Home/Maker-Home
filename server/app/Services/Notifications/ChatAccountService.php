<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Notifications\Channel;
use App\Enums\Notifications\TiedBy;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Support\Api\StandardRefusals;
use App\Support\Integrations\InstalledProvider;
use App\Support\People\PersonMerge;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * People's accounts at chat transports (docs/design.md SLK-2, D149). A transport is one that declares it
 * carries chat and has a record, which a provider an admin has never changed lacks; it may be off, so an
 * account can be tied before the transport is put in use.
 */
final readonly class ChatAccountService implements ChatAccounts
{
    /**
     * @param  ConnectionInterface  $database  The transaction each write runs in.
     */
    public function __construct(private ConnectionInterface $database) {}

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
     */
    #[\Override]
    public function tie(Person $person, InstalledProvider $provider, string $account, TiedBy $tiedBy): ChatAccount|Refusal
    {
        $recordId = $provider->recordId;
        if ($recordId === null || ! MessageTransports::carries($provider, Channel::ChatDirectMessage)) {
            return StandardRefusals::notFound();
        }

        return $this->database->transaction(function () use ($person, $recordId, $account, $tiedBy): ChatAccount {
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
