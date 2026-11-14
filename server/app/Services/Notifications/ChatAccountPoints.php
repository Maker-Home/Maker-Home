<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\People\ChatAccounts;
use App\Enums\Notifications\Channel;
use App\Models\Integrations\ProviderRecord;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\UntiedChatAccount;
use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UntiedChatAccountView;
use App\Support\PublicId;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;

/**
 * People's chat accounts as the people part reads them (docs/design.md SLK-2, MSG-6): each account a way
 * to reach the person by a direct message, not working while its account is on the do-not-send list,
 * and the accounts an admin untied from them by hand. The accounts themselves are this part's, kept by
 * the chat account service.
 */
final readonly class ChatAccountPoints implements ChatAccounts
{
    /**
     * @param  ChatAccountService  $accounts  The chat accounts.
     * @param  DoNotSend  $doNotSend  The do-not-send list.
     * @param  ConnectionInterface  $database  Reads who holds one.
     */
    public function __construct(
        private ChatAccountService $accounts,
        private DoNotSend $doNotSend,
        private ConnectionInterface $database,
    ) {}

    /**
     * A person's chat accounts, oldest first, each as a way to reach them.
     *
     * @param  Person  $person  The person.
     * @return list<ReachablePoint>
     *
     * @throws \LogicException When a chat account's transport has no public id, which only a broken row can be.
     */
    #[\Override]
    public function of(Person $person): array
    {
        $accounts = $this->accounts->of($person);
        $providerIds = ProviderRecord::query()->whereKey(array_map(static fn (ChatAccount $account): int => $account->provider_id, $accounts))->pluck('public_id', 'id')->all();
        $points = [];
        foreach ($accounts as $account) {
            $providerId = PublicId::fromText((string) ($providerIds[$account->provider_id] ?? ''));
            if (! $providerId instanceof PublicId) {
                throw new \LogicException('A chat account names its transport.');
            }
            $points[] = new ReachablePoint(Channel::ChatDirectMessage, $providerId, $account->account, $this->doNotSend->reasonFor($account->account), $account->tied_by);
        }

        return $points;
    }

    /**
     * The accounts an admin untied from the person by hand, oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<UntiedChatAccountView>
     *
     * @throws \LogicException When an untied account's transport has no public id, which only a broken row can be.
     */
    #[\Override]
    public function untiedOf(Person $person): array
    {
        $untied = array_values(UntiedChatAccount::query()->where('person_id', $person->id)->orderBy('id')->get()->all());
        if ($untied === []) {
            return [];
        }
        $providerIds = ProviderRecord::query()->whereKey(array_map(static fn (UntiedChatAccount $one): int => $one->provider_id, $untied))->pluck('public_id', 'id')->all();

        return array_map(static function (UntiedChatAccount $one) use ($providerIds): UntiedChatAccountView {
            $providerId = PublicId::fromText((string) ($providerIds[$one->provider_id] ?? ''));
            if (! $providerId instanceof PublicId) {
                throw new \LogicException('An untied chat account names its transport.');
            }

            return new UntiedChatAccountView($providerId, $one->account);
        }, $untied);
    }

    /**
     * A query of the row keys of the people who have a chat account: one column, `person_id`.
     */
    #[\Override]
    public function holders(): Builder
    {
        return $this->database->table('chat_accounts')->select('person_id');
    }
}
