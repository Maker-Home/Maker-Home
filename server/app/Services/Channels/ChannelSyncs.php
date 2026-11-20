<?php

declare(strict_types=1);

namespace App\Services\Channels;

use App\Contracts\Capabilities\PlaceAdditions;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Channels\AutomaticChannelProblem;
use App\Enums\Channels\ChannelChange;
use App\Enums\Integrations\PlaceMemberChange;
use App\Enums\Integrations\PluginWork;
use App\Jobs\Channels\SendChannelNotice;
use App\Models\Channels\AutomaticChannel;
use App\Models\Notifications\ChatAccount;
use App\Models\People\Person;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Support\Channels\ChannelNotices;
use App\Support\Channels\ChannelSettings;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PeopleSets\PeopleSets;
use App\Support\Refusal;
use Illuminate\Contracts\Bus\Dispatcher;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps each automatic channel to its set of people (docs/design.md SLK-4, D96, SLK-9, SLK-11, P8, P14).
 *
 * A run reads the channel's members from its chat transport, then:
 * - records an addition for every qualifying person who has none, and adds, in one call for each
 *   thousand, those of them who are not in the channel. Qualifying is being in the set now with an
 *   account tied to the person at that transport. A person with an addition who is no longer in the
 *   channel left by choice and is not put back; their addition goes when they stop qualifying, so they
 *   are added again once they qualify again.
 * - removes every account in the channel tied to a person on record who does not qualify, whoever was
 *   there before the channel was automatic included, deletes their addition and tells the person, by a
 *   notice they cannot turn off. A set that only grows, as the registry reads it for the set's record,
 *   removes nobody, and a set that names who left it removes only them. A run removes at most the number a
 *   setting gives, {@see ChannelSettings::REMOVALS_PER_RUN}, and says on the channel that more wait for
 *   the next runs; a removal the chat service refused before waits behind the others.
 * - leaves alone every account tied to nobody here, the app's own among them.
 *
 * Where the chat service does not allow an addition or a removal, the membership role is told, once for
 * that person and channel until the change is no longer wanted or was made by hand. The notices go by a
 * queued job each, so one that cannot be handed over now is tried again. Nothing is posted in the channel,
 * and no person's standing is told to anyone but the person removed and the role.
 *
 * A transport that cannot be asked, or a channel it cannot read, changes nothing more in that run, and
 * the next run completes it. How each run finished is kept on the channel ({@see ChannelSyncMarks}). Two
 * runs of one channel never work at once: each holds a claim on the channel, on the database connection,
 * which goes when the run ends or its process dies, and a run that finds it held leaves that channel.
 */
final readonly class ChannelSyncs
{
    /** The claim a run holds on a channel while it works, before the channel's row key. */
    public const string LOCK_PREFIX = 'channels.sync.';

    /** The most pages of a channel's members one run reads. */
    public const int MOST_MEMBER_PAGES = 200;

    /** The path of a person's page at the frontend, before the person's id. */
    public const string PERSON_PAGE_PATH = '/admin/people/';

    /**
     * @param  AutomaticChannels  $channels  The channels.
     * @param  PluginRegistry  $registry  The chat transports.
     * @param  PeopleSets  $sets  Who qualifies.
     * @param  ChannelMemberMarks  $marks  The additions and refusals.
     * @param  ChannelSyncMarks  $syncs  How each run finished.
     * @param  NamedLock  $locks  Keeps two runs of a channel apart.
     * @param  SettingsReader  $settings  The bound on removals.
     * @param  Dispatcher  $jobs  Pushes the notices.
     * @param  LoggerInterface  $log  The log.
     * @param  ClockInterface  $clock  When a person was removed, which names the notice.
     */
    public function __construct(
        private AutomaticChannels $channels,
        private PluginRegistry $registry,
        private PeopleSets $sets,
        private ChannelMemberMarks $marks,
        private ChannelSyncMarks $syncs,
        private NamedLock $locks,
        private SettingsReader $settings,
        private Dispatcher $jobs,
        private LoggerInterface $log,
        private ClockInterface $clock,
    ) {}

    /**
     * Keep every automatic channel to its set, in the order they were made. A channel that fails is
     * logged and stops no other.
     *
     * @return int How many channels were kept, a run that met a problem included.
     */
    public function syncAll(): int
    {
        $synced = 0;
        foreach ($this->channels->all() as $channel) {
            try {
                if ($this->sync($channel)) {
                    $synced++;
                }
            } catch (\Throwable $failure) {
                $this->log->error('An automatic channel could not be kept to its set; the others are', ['automaticChannelId' => $channel->public_id, 'exception' => $failure]);
            }
        }

        return $synced;
    }

    /**
     * Keep one channel to its set, unless another run is at work on it. Outside any transaction: each
     * change is written as it is made, so a run that dies leaves what it did.
     *
     * @param  AutomaticChannel  $channel  The channel.
     * @return bool Whether this run worked on it; false when another run holds its claim.
     */
    public function sync(AutomaticChannel $channel): bool
    {
        $lock = self::LOCK_PREFIX.$channel->id;
        if (! $this->locks->takeForSession($lock, 0.0)) {
            $this->log->info('Another run is keeping this automatic channel; this one leaves it', ['automaticChannelId' => $channel->public_id]);

            return false;
        }
        try {
            $problem = $this->work($channel);
            $this->syncs->mark($channel->id, $problem);
            $this->log->info('Automatic channel kept to its set', ['automaticChannelId' => $channel->public_id, 'problem' => $problem?->value]);

            return true;
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * The work of one run on a channel.
     *
     * @param  AutomaticChannel  $channel  The channel.
     * @return ?AutomaticChannelProblem What stopped it or held part of it over; null for nothing.
     */
    private function work(AutomaticChannel $channel): ?AutomaticChannelProblem
    {
        $plugin = $this->channels->pluginOf($channel);
        if ($plugin === null || $plugin->recordId === null || ! PluginWork::Ongoing->allowedIn($plugin->state)) {
            return AutomaticChannelProblem::NotKept;
        }
        $transport = $this->registry->messageTransport($plugin, PluginWork::Ongoing);
        if ($transport instanceof Refusal) {
            return $transport->code === RefusalCode::Unavailable && $plugin->unfit === null ? AutomaticChannelProblem::Unavailable : AutomaticChannelProblem::NotKept;
        }
        if (! $transport->keepsPlaceMembers()) {
            return AutomaticChannelProblem::NotKept;
        }
        $members = $this->members($transport, $channel->place);
        if ($members instanceof AutomaticChannelProblem) {
            return $members;
        }
        $inChannel = array_fill_keys($members, true);
        $qualifying = $this->qualifying($channel, $plugin->recordId);
        $additions = $this->marks->additions($channel->id);
        $this->marks->forgetAdditions($channel->id, array_values(array_diff(array_keys($additions), array_keys($qualifying))));

        $problem = $this->add($channel, $plugin, $transport, $qualifying, $additions, $inChannel);
        if ($problem !== null) {
            return $problem;
        }

        return $this->sets->onlyGrows($channel->peopleSet()) ? null : $this->remove($channel, $plugin, $transport, $qualifying, $inChannel, $this->sets->left($channel->peopleSet()));
    }

    /**
     * Every member of a channel, page by page.
     *
     * @param  GuardedMessageTransportPlugin  $transport  The transport.
     * @param  string  $place  The channel's id there.
     * @return list<string>|AutomaticChannelProblem The accounts; the problem when it could not be read whole.
     */
    private function members(GuardedMessageTransportPlugin $transport, string $place): array|AutomaticChannelProblem
    {
        $members = [];
        $cursor = null;
        for ($pages = 0; $pages < self::MOST_MEMBER_PAGES; $pages++) {
            $page = $transport->listPlaceMembers($place, $cursor);
            if ($page instanceof Refusal) {
                return $page->code === RefusalCode::NoWorkingChannel ? AutomaticChannelProblem::ChannelUnreadable : AutomaticChannelProblem::Unavailable;
            }
            array_push($members, ...$page->accounts);
            $cursor = $page->nextCursor;
            if ($cursor === null) {
                return array_values(array_unique($members));
            }
        }

        // A channel longer than a run reads is not known whole, so nobody is removed by what is missing.
        return AutomaticChannelProblem::ChannelUnreadable;
    }

    /**
     * The people who qualify now: in the set, with an account tied to them at the transport.
     *
     * @param  AutomaticChannel  $channel  The channel.
     * @param  int  $pluginRecordId  The transport's row key.
     * @return array<int, string> The account, by the person's row key.
     */
    private function qualifying(AutomaticChannel $channel, int $pluginRecordId): array
    {
        $keys = array_map(static fn (Person $person): int => $person->id, $this->sets->people($channel->peopleSet()));
        $accounts = [];
        foreach (array_chunk($keys, 1000) as $chunk) {
            foreach (ChatAccount::query()->where('plugin_id', $pluginRecordId)->whereIn('person_id', $chunk)->get(['person_id', 'account']) as $tie) {
                $accounts[$tie->person_id] = $tie->account;
            }
        }

        return $accounts;
    }

    /**
     * Record an addition for every qualifying person who has none, and add those not in the channel.
     *
     * @param  AutomaticChannel  $channel  The channel.
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  GuardedMessageTransportPlugin  $transport  It, guarded.
     * @param  array<int, string>  $qualifying  Who qualifies, with their accounts.
     * @param  array<int, string>  $additions  Who had an addition before this run.
     * @param  array<string, true>  $inChannel  The accounts in the channel.
     * @return ?AutomaticChannelProblem The problem when the transport could not be asked.
     */
    private function add(AutomaticChannel $channel, InstalledPlugin $plugin, GuardedMessageTransportPlugin $transport, array $qualifying, array $additions, array $inChannel): ?AutomaticChannelProblem
    {
        $new = array_diff_key($qualifying, $additions);
        $present = array_filter($new, static fn (string $account): bool => isset($inChannel[$account]));
        $this->marks->recordAdditions($channel->id, $present);
        $refused = $this->marks->refusals($channel->id, ChannelChange::Add);
        $settled = array_keys(array_diff_key($refused, array_diff_key($new, $present)));
        $this->marks->forgetRefusals($channel->id, ChannelChange::Add, $settled);
        $absent = array_diff_key($new, $present);
        $people = array_flip($absent);
        foreach (array_chunk(array_values($absent), PlaceAdditions::MOST) as $accounts) {
            $answer = $transport->addPlaceMembers($channel->place, $accounts);
            if ($answer instanceof Refusal) {
                return AutomaticChannelProblem::Unavailable;
            }
            $added = [];
            foreach ($answer->added as $account) {
                $added[$people[$account]] = $account;
            }
            $this->marks->recordAdditions($channel->id, $added);
            $this->marks->forgetRefusals($channel->id, ChannelChange::Add, array_keys($added));
            foreach ($answer->notAllowed as $account) {
                $this->refused($channel, $plugin, $people[$account], ChannelChange::Add);
            }
        }

        return null;
    }

    /**
     * Remove the accounts in the channel tied to a person on record who does not qualify, at most the
     * setting's number, the removals refused before last.
     *
     * @param  AutomaticChannel  $channel  The channel.
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  GuardedMessageTransportPlugin  $transport  It, guarded.
     * @param  array<int, string>  $qualifying  Who qualifies, with their accounts.
     * @param  array<string, true>  $inChannel  The accounts in the channel.
     * @param  ?list<int>  $left  The people who left the set, where it names them: only they are removed. Null where everyone not in it has left.
     * @return ?AutomaticChannelProblem The problem when the transport could not be asked, or more wait.
     */
    private function remove(AutomaticChannel $channel, InstalledPlugin $plugin, GuardedMessageTransportPlugin $transport, array $qualifying, array $inChannel, ?array $left): ?AutomaticChannelProblem
    {
        $leaving = $left === null ? null : array_fill_keys($left, true);
        $tied = [];
        foreach (array_chunk(array_keys($inChannel), 1000) as $chunk) {
            foreach (ChatAccount::query()->where('plugin_id', $plugin->recordId)->whereIn('account', array_map(strval(...), $chunk))->orderBy('person_id')->get(['person_id', 'account']) as $tie) {
                if (! isset($qualifying[$tie->person_id]) && ($leaving === null || isset($leaving[$tie->person_id]))) {
                    $tied[$tie->person_id] = $tie->account;
                }
            }
        }
        $refused = $this->marks->refusals($channel->id, ChannelChange::Remove);
        $this->marks->forgetRefusals($channel->id, ChannelChange::Remove, array_keys(array_diff_key($refused, $tied)));
        ksort($tied);
        $first = array_diff_key($tied, $refused);
        $last = array_intersect_key($tied, $refused);
        $most = min(ChannelSettings::MOST_REMOVALS_PER_RUN, max(1, $this->settings->integer(ChannelSettings::REMOVALS_PER_RUN)));
        $calls = 0;
        foreach ($first + $last as $personKey => $account) {
            if ($calls >= $most) {
                return AutomaticChannelProblem::RemovalsLeftOver;
            }
            $calls++;
            $answer = $transport->removePlaceMember($channel->place, $account);
            if ($answer instanceof Refusal) {
                return AutomaticChannelProblem::Unavailable;
            }
            if ($answer === PlaceMemberChange::NotAllowed) {
                $this->refused($channel, $plugin, $personKey, ChannelChange::Remove);

                continue;
            }
            $this->marks->forgetAdditions($channel->id, [$personKey]);
            $this->marks->forgetRefusals($channel->id, ChannelChange::Remove, [$personKey]);
            $this->tell($channel, ChannelNotices::REMOVED, $personKey, [
                'channelName' => $channel->name,
                'people' => $this->channels->peopleWords($channel->peopleSet()),
            ], 'automaticChannel.'.$channel->public_id.'.removed.'.$personKey.'.'.$this->clock->now()->format('U.u'));
        }

        return null;
    }

    /**
     * Record that the chat service did not allow a change for a person, and tell the role the first time.
     *
     * @param  AutomaticChannel  $channel  The channel.
     * @param  InstalledPlugin  $plugin  The transport.
     * @param  int  $personKey  The person's row key.
     * @param  ChannelChange  $change  The change.
     */
    private function refused(AutomaticChannel $channel, InstalledPlugin $plugin, int $personKey, ChannelChange $change): void
    {
        if (! $this->marks->recordRefusal($channel->id, $personKey, $change)) {
            return;
        }
        $since = $this->marks->refusals($channel->id, $change)[$personKey] ?? null;
        $this->tell(
            $channel,
            $change === ChannelChange::Add ? ChannelNotices::NOT_ADDED : ChannelNotices::NOT_REMOVED,
            $personKey,
            ['channelName' => $channel->name, 'chatService' => $plugin->name()],
            'automaticChannel.'.$channel->public_id.'.'.$change->value.'Refused.'.$personKey.'.'.($since?->format('U.u') ?? '0'),
        );
    }

    /**
     * Push the job that sends a notice about a person.
     *
     * @param  AutomaticChannel  $channel  The channel.
     * @param  string  $key  The notice.
     * @param  int  $personKey  The person's row key.
     * @param  array<string, string>  $values  The channel's values.
     * @param  string  $origin  What makes a repeat a repeat.
     */
    private function tell(AutomaticChannel $channel, string $key, int $personKey, array $values, string $origin): void
    {
        $person = Person::query()->whereKey($personKey)->first();
        if ($person === null) {
            return;
        }
        $this->jobs->dispatch(new SendChannelNotice($key, $person->public_id, $values, $origin));
        $this->log->info('Automatic channel notice pushed', ['automaticChannelId' => $channel->public_id, 'notificationKey' => $key, 'personId' => $person->public_id]);
    }
}
