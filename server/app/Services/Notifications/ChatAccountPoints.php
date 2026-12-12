<?php

declare(strict_types=1);

namespace App\Services\Notifications;

use App\Contracts\Notifications\SuppressionList;
use App\Contracts\People\ChatAccounts;
use App\Enums\Notifications\Channel;
use App\Models\Integrations\PluginRecord;
use App\Models\Notifications\ChatAccount;
use App\Models\Notifications\UnlinkedChatAccount;
use App\Models\People\Person;
use App\Support\People\ReachablePoint;
use App\Support\People\UnlinkedChatAccountView;
use App\Support\PublicId;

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
     * @param  SuppressionList  $doNotSend  The do-not-send list.
     */
    public function __construct(
        private ChatAccountService $accounts,
        private SuppressionList $doNotSend,
    ) {}

    /**
     * A person's chat accounts, oldest first, each as a way to reach them.
     *
     * @param  Person  $person  The person.
     * @return list<ReachablePoint>
     */
    #[\Override]
    public function getAccounts(Person $person): array
    {
        return $this->getAccountsByPerson([$person])[$person->id] ?? [];
    }

    /**
     * The accounts an admin untied from the person by hand, oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<UnlinkedChatAccountView>
     */
    #[\Override]
    public function getUnlinkedAccounts(Person $person): array
    {
        return $this->getUnlinkedAccountsByPerson([$person])[$person->id] ?? [];
    }

    /**
     * The chat accounts of each of some people, oldest first, each as a way to reach them: the accounts,
     * their transports and the do-not-send list each read once for all of them.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<ReachablePoint>> By the people's row keys.
     *
     * @throws \LogicException When a chat account's transport has no public id, which only a broken row can be.
     */
    #[\Override]
    public function getAccountsByPerson(array $people): array
    {
        $accounts = $this->accounts->ofEach($people);
        if ($accounts === []) {
            return [];
        }
        $all = array_merge(...array_values($accounts));
        $plugins = $this->plugins(array_map(static fn (ChatAccount $account): int => $account->plugin_id, $all));
        $reasons = $this->doNotSend->getReasons(array_map(static fn (ChatAccount $account): string => $account->account, $all));
        $points = [];
        foreach ($accounts as $personKey => $ofPerson) {
            foreach ($ofPerson as $account) {
                $points[$personKey][] = new ReachablePoint(Channel::ChatDirectMessage, self::pluginId($plugins, $account->plugin_id, 'A chat account names its transport.'), $plugins[$account->plugin_id]->name, $account->account, $reasons[mb_strtolower($account->account)] ?? null, $account->linked_by);
            }
        }

        return $points;
    }

    /**
     * The accounts an admin untied from each of some people by hand, oldest first, with their transports
     * read once for all of them.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, list<UnlinkedChatAccountView>> By the people's row keys.
     *
     * @throws \LogicException When an untied account's transport has no public id, which only a broken row can be.
     */
    #[\Override]
    public function getUnlinkedAccountsByPerson(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $untied = array_values(UnlinkedChatAccount::query()->whereIn('person_id', array_map(static fn (Person $person): int => $person->id, $people))->orderBy('id')->get()->all());
        if ($untied === []) {
            return [];
        }
        $plugins = $this->plugins(array_map(static fn (UnlinkedChatAccount $one): int => $one->plugin_id, $untied));
        $views = [];
        foreach ($untied as $one) {
            $views[$one->person_id][] = new UnlinkedChatAccountView(self::pluginId($plugins, $one->plugin_id, 'An untied chat account names its transport.'), $plugins[$one->plugin_id]->name, $one->account);
        }

        return $views;
    }

    /**
     * The transports of some row keys, in one read.
     *
     * @param  list<int>  $keys  Their row keys.
     * @return array<int, PluginRecord> By row key.
     */
    private function plugins(array $keys): array
    {
        /** @var array<int, PluginRecord> */
        return PluginRecord::query()->whereKey(array_values(array_unique($keys)))->get()->keyBy('id')->all();
    }

    /**
     * The public id of a transport an account names.
     *
     * @param  array<int, PluginRecord>  $plugins  The transports read, by row key.
     * @param  int  $key  The transport's row key.
     * @param  string  $broken  What a broken row is said to break.
     *
     * @throws \LogicException When the transport is not there or has no public id, which only a broken row can be.
     */
    private static function pluginId(array $plugins, int $key, string $broken): PublicId
    {
        $plugin = $plugins[$key] ?? null;
        $pluginId = PublicId::fromText($plugin instanceof PluginRecord ? $plugin->public_id : '');
        if (! $pluginId instanceof PublicId) {
            throw new \LogicException($broken);
        }

        return $pluginId;
    }
}
