<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\DoNotSend;
use App\Contracts\People\ChatAccounts;
use App\Enums\Notifications\Channel;
use App\Models\Integrations\PluginRecord;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\UntiedChatAccount;
use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UntiedChatAccountView;
use App\Support\PublicId;
use Illuminate\Database\ConnectionResolverInterface;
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
     * @param  ConnectionResolverInterface  $connections  Reads who holds one. Its default connection is asked at each call.
     */
    public function __construct(
        private ChatAccountService $accounts,
        private DoNotSend $doNotSend,
        private ConnectionResolverInterface $connections,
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
        $plugins = $accounts === [] ? [] : PluginRecord::query()->whereKey(array_map(static fn (ChatAccount $account): int => $account->plugin_id, $accounts))->get()->keyBy('id')->all();
        $points = [];
        foreach ($accounts as $account) {
            $plugin = $plugins[$account->plugin_id] ?? null;
            $pluginId = PublicId::fromText($plugin instanceof PluginRecord ? $plugin->public_id : '');
            if (! $plugin instanceof PluginRecord || ! $pluginId instanceof PublicId) {
                throw new \LogicException('A chat account names its transport.');
            }
            $points[] = new ReachablePoint(Channel::ChatDirectMessage, $pluginId, $plugin->name, $account->account, $this->doNotSend->reasonFor($account->account), $account->tied_by);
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
        $plugins = PluginRecord::query()->whereKey(array_map(static fn (UntiedChatAccount $one): int => $one->plugin_id, $untied))->get()->keyBy('id')->all();

        return array_map(static function (UntiedChatAccount $one) use ($plugins): UntiedChatAccountView {
            $plugin = $plugins[$one->plugin_id] ?? null;
            $pluginId = PublicId::fromText($plugin instanceof PluginRecord ? $plugin->public_id : '');
            if (! $plugin instanceof PluginRecord || ! $pluginId instanceof PublicId) {
                throw new \LogicException('An untied chat account names its transport.');
            }

            return new UntiedChatAccountView($pluginId, $plugin->name, $one->account);
        }, $untied);
    }

    /**
     * A query of the row keys of the people who have a chat account: one column, `person_id`.
     */
    #[\Override]
    public function holders(): Builder
    {
        return $this->connections->connection()->table('chat_accounts')->select('person_id');
    }
}
