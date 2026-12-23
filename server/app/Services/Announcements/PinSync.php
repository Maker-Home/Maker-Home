<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Contracts\Capabilities\MessageDestination;
use App\Contracts\NamedLock;
use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\MessageTransportAbility;
use App\Enums\Integrations\PluginState;
use App\Models\Announcements\Announcement;
use App\Models\Announcements\AnnouncementPin;
use App\Models\Announcements\PinnedDestination;
use App\Services\Integrations\GuardedMessageTransportPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Notifications\PostDestinations;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\PinRun;
use App\Support\Announcements\PinText;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Keeps each current announcement in the pinned destinations it ticked (MSG-12, MSG-1), and gives each
 * destination back what it held before once the last of them has ended, unless a person changed it. What
 * the job each minute does, under a lock of its own, so two runs at once are one after the other and the
 * second, finding the lock held, does nothing. Nothing else queues a step: a post, a change and a retire are
 * picked up on the next run.
 *
 * A run takes each destination that a tick of an announcement not ended names, or that an open holding
 * holds, and works out what it should hold ({@see PinText}), from the text it held before and its current
 * announcements, never storing that. It writes only where that differs from what it last wrote, and only
 * after a read of the destination answers what the plugin answered at the last write, so a person's change
 * is never overwritten: a read that answers anything else leaves the destination alone until every
 * announcement that ticked it has ended. A read is compared with what the plugin answered, never with what
 * it was handed, so a plugin that normalizes the text is never taken for a person; and a read that answers
 * the text worked out now, or the text handed at the last write while its answer was not kept, is a write
 * whose answer was lost, kept and not written again. A person who changes the destination between the read
 * and the write is overwritten: the window is one call long. Every call to a plugin is made outside any
 * transaction, and what it answered is then kept by one write. The plugins are read only once a destination
 * needs one, so a minute with nothing to call reads none. A destination whose plugin is not found, is off,
 * does not fit, cannot be made, or does not declare that it keeps pinned destinations is left for that run
 * and tried again on the next. So is a destination a plugin cannot reach now. Any other refusal fails the
 * holding, and a failed holding is never written again.
 */
final readonly class PinSync
{
    /** The lock a run holds. */
    public const string LOCK = 'announcements.pinnedDestinations';

    /** Why a holding failed whose destination its plugin does not list with the most it holds. */
    public const string NOT_LISTED = 'The messaging plugin no longer lists this destination as one it keeps an announcement in.';

    /**
     * @param  NamedLock  $locks  The run's lock.
     * @param  PluginRegistry  $registry  The plugins, and each one made to be called.
     * @param  PostDestinations  $destinations  The destinations a plugin lists now, with the most each holds.
     * @param  ConnectionResolverInterface  $connections  The transaction each write runs in. Its default
     *                                                    connection is asked at each call.
     * @param  ClockInterface  $clock  The time now, read once a run.
     * @param  LoggerInterface  $log  A destination that could not be kept, which stops no other.
     */
    public function __construct(
        private NamedLock $locks,
        private PluginRegistry $registry,
        private PostDestinations $destinations,
        private ConnectionResolverInterface $connections,
        private ClockInterface $clock,
        private LoggerInterface $log,
    ) {}

    /**
     * Keep every destination that needs it, once.
     *
     * @return ?PinRun What the run did; null where another run holds the lock.
     */
    public function run(): ?PinRun
    {
        if (! $this->locks->acquireForSession(self::LOCK, 0)) {
            return null;
        }
        try {
            $now = CarbonImmutable::instance($this->clock->now())->utc();
            $counts = ['opened' => 0, 'written' => 0, 'leftChanged' => 0, 'failed' => 0, 'closed' => 0];
            $plugins = null;
            $keepers = [];
            $listings = [];
            foreach ($this->pinsToKeep($now) as [$pluginId, $destination]) {
                // The plugins are read, and each made, only once a destination needs one: a minute with nothing
                // to call reads none.
                $keeper = function () use ($pluginId, &$plugins, &$keepers): array|false {
                    if ($plugins === null) {
                        $plugins = [];
                        foreach ($this->registry->installed() as $plugin) {
                            if ($plugin->recordId !== null) {
                                $plugins[$plugin->recordId] = $plugin;
                            }
                        }
                    }
                    $plugin = $plugins[$pluginId] ?? null;
                    $transport = $keepers[$pluginId] ??= $this->keeper($plugin);

                    return $transport === false || $plugin === null ? false : [$transport, $plugin];
                };
                try {
                    $this->step($pluginId, $destination, $keeper, $now, $listings, $counts);
                } catch (\Throwable $failure) {
                    $this->log->error('A pinned destination could not be kept; the others are', ['destination' => $destination, 'exception' => $failure]);
                }
            }

            return new PinRun($counts['opened'], $counts['written'], $counts['leftChanged'], $counts['failed'], $counts['closed']);
        } finally {
            $this->locks->releaseForSession(self::LOCK);
        }
    }

    /**
     * The row keys of the plugins that can keep an announcement in a pinned destination now: on, fitting,
     * and declaring the ability. Where an announcement waits for its plugin is worked out from it.
     *
     * @return array<int, true> By the plugin's row key.
     */
    public function keepingPlugins(): array
    {
        $keeping = [];
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId !== null && self::canKeep($plugin)) {
                $keeping[$plugin->recordId] = true;
            }
        }

        return $keeping;
    }

    /**
     * Keep one destination. Its plugin is asked for only where the destination needs a call, a tick to be taken in or
     * its holding closed; where the plugin cannot keep it now, nothing is done at the destination this run.
     *
     * @param  int  $pluginId  The plugin's row key.
     * @param  string  $destination  The plugin's own id for the destination.
     * @param  \Closure(): (array{0: GuardedMessageTransportPlugin, 1: InstalledPlugin}|false)  $keeper  The
     *                                                                                                   plugin made to be called, and as installed; false where it cannot keep the destination now.
     * @param  CarbonImmutable  $now  The run's moment.
     * @param  array<int, list<MessageDestination>|Refusal>  $listings  What each plugin listed this run, by
     *                                                                  row key.
     * @param  array{opened: int, written: int, leftChanged: int, failed: int, closed: int}  $counts  What the
     *                                                                                                run did so far.
     */
    private function step(int $pluginId, string $destination, \Closure $keeper, CarbonImmutable $now, array &$listings, array &$counts): void
    {
        $ticks = array_values(AnnouncementPin::query()->where('plugin_id', $pluginId)->where('destination', $destination)
            ->whereIn('announcement_id', self::notEnded($now))->orderBy('id')->get()->all());
        $announcements = $ticks === [] ? [] : Announcement::query()->whereIn('id', array_map(static fn (AnnouncementPin $tick): int => $tick->announcement_id, $ticks))->get()->keyBy('id')->all();
        $current = self::current($ticks, $announcements, $now);
        $holding = PinnedDestination::query()->where('plugin_id', $pluginId)->where('destination', $destination)->whereNull('ended_at')->first();
        if ($holding === null) {
            if ($current === []) {
                return;
            }
            $found = $keeper();
            if ($found === false) {
                return;
            }
            [$transport, $plugin] = $found;
            $holding = $this->open($pluginId, $destination, $transport, $plugin, $current, $now, $listings, $counts);
            if ($holding === null || $holding->isLeft()) {
                return;
            }
            $text = $this->textOf($holding, $current, $announcements);
            if ($text === $holding->held_before) {
                $this->save($holding, ['written_text' => $text]);
            } else {
                $this->write($holding, $transport, $text, $now, $counts);
            }
        } else {
            $text = $holding->isLeft() ? null : $this->textOf($holding, $current, $announcements);
            $loose = array_any($current, static fn (AnnouncementPin $tick): bool => $tick->holding_id === null);
            if (! $loose && ($text === null || $text === $holding->written_text) && ! self::closes($holding, $ticks, $current)) {
                return;
            }
            $found = $keeper();
            if ($found === false) {
                return;
            }
            $this->attach($holding, $current);
            if ($text !== null) {
                $this->keep($holding, $found[0], $text, $now, $counts);
            }
        }
        if (self::closes($holding, $ticks, $current)) {
            $this->save($holding, ['ended_at' => $now]);
            $counts['closed']++;
        }
    }

    /**
     * Whether an open holding is done: one left or failed once no announcement of its destination is current or
     * scheduled, and one kept once none is current and the text before is what was last written there.
     *
     * @param  PinnedDestination  $holding  The holding.
     * @param  list<AnnouncementPin>  $ticks  The ticks of the destination's announcements not ended.
     * @param  list<AnnouncementPin>  $current  The ticks of its current announcements.
     */
    private static function closes(PinnedDestination $holding, array $ticks, array $current): bool
    {
        return $holding->isLeft() ? $ticks === [] : ($current === [] && $holding->written_text === $holding->held_before);
    }

    /**
     * Open a holding of a destination none holds, for its current announcements: the destination listed and read, the
     * holding written with what it held and the ticks of the current announcements given it, and committed
     * before anything is written to the destination. A destination not listed with the most it holds, or a read refused
     * for good, opens it failed.
     *
     * @param  int  $pluginId  The plugin's row key.
     * @param  string  $destination  The destination.
     * @param  GuardedMessageTransportPlugin  $transport  The plugin.
     * @param  InstalledPlugin  $plugin  The plugin, as installed.
     * @param  list<AnnouncementPin>  $current  The ticks of the current announcements.
     * @param  CarbonImmutable  $now  The run's moment.
     * @param  array<int, list<MessageDestination>|Refusal>  $listings  What each plugin listed this run, by
     *                                                                  row key.
     * @param  array{opened: int, written: int, leftChanged: int, failed: int, closed: int}  $counts  What the
     *                                                                                                run did so far.
     * @return ?PinnedDestination The holding opened; null where the plugin cannot be asked now.
     */
    private function open(int $pluginId, string $destination, GuardedMessageTransportPlugin $transport, InstalledPlugin $plugin, array $current, CarbonImmutable $now, array &$listings, array &$counts): ?PinnedDestination
    {
        $listed = $listings[$pluginId] ??= $this->destinations->list($plugin->id);
        if ($listed instanceof Refusal) {
            return null;
        }
        $most = null;
        foreach ($listed as $one) {
            $most = $one->id === $destination ? $one->descriptionMaxLength : $most;
        }
        $fields = ['plugin_id' => $pluginId, 'destination' => $destination];
        if ($most === null) {
            $read = new Refusal(RefusalCode::ChannelUnsupported, self::NOT_LISTED, 'The plugin does not list the destination with a descriptionMaxLength.');
        } else {
            $read = $transport->getDescription($destination);
            if ($read instanceof Refusal && $read->code === RefusalCode::Unavailable) {
                return null;
            }
        }
        $fields += $read instanceof Refusal
            ? ['failed_at' => $now, 'failure_reason' => $read->message]
            : ['most' => $most, 'held_before' => $read, 'shown_text' => $read, 'written_text' => null];

        $holding = $this->connections->connection()->transaction(function () use ($fields, $current): PinnedDestination {
            $holding = new PinnedDestination($fields);
            $holding->save();
            foreach ($current as $tick) {
                $tick->holding_id = $holding->id;
                $tick->save();
            }

            return $holding;
        });
        $counts['opened']++;
        if ($read instanceof Refusal) {
            $counts['failed']++;
        }

        return $holding;
    }

    /**
     * Bring an open holding that is neither left nor failed to the text worked out now: nothing where that is
     * the text last written; else the destination is read, and written only where it answers what the plugin
     * last answered.
     * A read that answers the text worked out now, or the text handed at a write whose answer was lost, is
     * the system's own write: it is kept as written, and only a text that differs is written after it.
     *
     * @param  PinnedDestination  $holding  The holding.
     * @param  GuardedMessageTransportPlugin  $transport  The plugin.
     * @param  string  $text  What the destination should hold now.
     * @param  CarbonImmutable  $now  The run's moment.
     * @param  array{opened: int, written: int, leftChanged: int, failed: int, closed: int}  $counts  What the
     *                                                                                                run did so far.
     */
    private function keep(PinnedDestination $holding, GuardedMessageTransportPlugin $transport, string $text, CarbonImmutable $now, array &$counts): void
    {
        if ($text === $holding->written_text) {
            return;
        }
        $read = $transport->getDescription($holding->destination);
        if ($read instanceof Refusal) {
            $this->refused($holding, $read, $now, $counts);

            return;
        }
        if ($read === $text) {
            // A write whose answer was lost: the destination holds it already.
            $this->save($holding, ['written_text' => $text, 'shown_text' => $read, 'pending_text' => null]);

            return;
        }
        if ($read !== $holding->shown_text && $holding->pending_text !== null && $read === $holding->pending_text) {
            // A write whose answer was lost, of a text that has changed since: the destination holds the system's own.
            $this->save($holding, ['written_text' => $read, 'shown_text' => $read, 'pending_text' => null]);
        }
        if ($read !== $holding->shown_text) {
            $this->save($holding, ['left_changed_at' => $now]);
            $counts['leftChanged']++;

            return;
        }
        $this->write($holding, $transport, $text, $now, $counts);
    }

    /**
     * Write a text to the destination, and keep what was handed and what the plugin answered. The text is kept as
     * being handed, and committed, before the call, so a write whose answer is lost is known for the
     * system's own at the next read even where the text to write has changed by then.
     *
     * @param  PinnedDestination  $holding  The holding.
     * @param  GuardedMessageTransportPlugin  $transport  The plugin.
     * @param  string  $text  The text.
     * @param  CarbonImmutable  $now  The run's moment.
     * @param  array{opened: int, written: int, leftChanged: int, failed: int, closed: int}  $counts  What the
     *                                                                                                run did so far.
     */
    private function write(PinnedDestination $holding, GuardedMessageTransportPlugin $transport, string $text, CarbonImmutable $now, array &$counts): void
    {
        $this->save($holding, ['pending_text' => $text]);
        $written = $transport->setDescription($holding->destination, $text);
        if ($written instanceof Refusal) {
            $this->refused($holding, $written, $now, $counts);

            return;
        }
        $this->save($holding, ['written_text' => $text, 'shown_text' => $written, 'pending_text' => null]);
        $counts['written']++;
    }

    /**
     * Answer a refusal of a call: one that passes changes nothing, and the next run tries again; any other
     * fails the holding with the refusal's words.
     *
     * @param  PinnedDestination  $holding  The holding.
     * @param  CarbonImmutable  $now  The run's moment.
     * @param  array{opened: int, written: int, leftChanged: int, failed: int, closed: int}  $counts  What the
     *                                                                                                run did so far.
     */
    private function refused(PinnedDestination $holding, Refusal $refusal, CarbonImmutable $now, array &$counts): void
    {
        if ($refusal->code === RefusalCode::Unavailable) {
            return;
        }
        $this->save($holding, ['failed_at' => $now, 'failure_reason' => $refusal->message]);
        $counts['failed']++;
    }

    /**
     * Give the ticks of the current announcements that no holding took in yet to an open holding, whether
     * it is kept, left or failed, so each answers how the holding stands.
     *
     * @param  PinnedDestination  $holding  The holding.
     * @param  list<AnnouncementPin>  $current  The ticks of the current announcements.
     */
    private function attach(PinnedDestination $holding, array $current): void
    {
        $loose = array_values(array_filter($current, static fn (AnnouncementPin $tick): bool => $tick->holding_id === null));
        if ($loose === []) {
            return;
        }
        $this->connections->connection()->transaction(static function () use ($holding, $loose): void {
            foreach ($loose as $tick) {
                $tick->holding_id = $holding->id;
                $tick->save();
            }
        });
    }

    /**
     * What a kept holding's destination should hold now.
     *
     * @param  PinnedDestination  $holding  The holding, neither left nor failed.
     * @param  list<AnnouncementPin>  $current  The ticks of the current announcements, in the order of their start.
     * @param  array<int, Announcement>  $announcements  The announcements, by row key.
     *
     * @throws \LogicException When the holding has no text before or no most, which only a failed one lacks.
     */
    private function textOf(PinnedDestination $holding, array $current, array $announcements): string
    {
        if ($holding->held_before === null || $holding->most === null) {
            throw new \LogicException('A holding that did not fail holds the text before and the most.');
        }

        return PinText::of($holding->held_before, array_map(static fn (AnnouncementPin $tick): array => [
            'id' => $tick->announcement_id,
            'short' => AnnouncementText::short($announcements[$tick->announcement_id]->title, $announcements[$tick->announcement_id]->body),
        ], $current), $holding->most)->text;
    }

    /**
     * Write some columns of a holding, in one transaction.
     *
     * @param  PinnedDestination  $holding  The holding.
     * @param  array<string, mixed>  $columns  The columns.
     */
    private function save(PinnedDestination $holding, array $columns): void
    {
        $holding->fill($columns);
        if ($holding->isDirty()) {
            $this->connections->connection()->transaction(static fn (): bool => $holding->save());
        }
    }

    /**
     * The plugin of a destination made to be called, where it can keep an announcement in a destination now; false where
     * it is not found, is off, does not fit, cannot be made, or does not declare the ability.
     *
     * @param  ?InstalledPlugin  $plugin  The plugin; null where none is installed with the row key.
     */
    private function keeper(?InstalledPlugin $plugin): GuardedMessageTransportPlugin|false
    {
        if ($plugin === null || ! self::canKeep($plugin)) {
            return false;
        }
        $transport = $this->registry->messageTransport($plugin);

        return $transport instanceof Refusal || ! $transport->managesChatChannelDescriptions() ? false : $transport;
    }

    /**
     * Whether a plugin is on, fits and declares that it keeps pinned destinations.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     */
    private static function canKeep(InstalledPlugin $plugin): bool
    {
        return $plugin->state === PluginState::InUse && $plugin->unfit === null && $plugin->can(MessageTransportAbility::ManagesChatChannelDescriptions);
    }

    /**
     * Every destination a run takes, each once, in a fixed order: each that a tick of an announcement not ended
     * names, and each that an open holding holds.
     *
     * @param  CarbonImmutable  $now  The run's moment.
     * @return list<array{0: int, 1: string}> The plugin's row key and the destination.
     */
    private function pinsToKeep(CarbonImmutable $now): array
    {
        $destinations = [];
        foreach (AnnouncementPin::query()->whereIn('announcement_id', self::notEnded($now))->distinct()->get(['plugin_id', 'destination']) as $tick) {
            $destinations[$tick->plugin_id.' '.$tick->destination] = [$tick->plugin_id, $tick->destination];
        }
        foreach (PinnedDestination::query()->whereNull('ended_at')->get(['plugin_id', 'destination']) as $holding) {
            $destinations[$holding->plugin_id.' '.$holding->destination] = [$holding->plugin_id, $holding->destination];
        }
        ksort($destinations);

        return array_values($destinations);
    }

    /**
     * The row keys of the announcements not ended at a moment: scheduled or current, by
     * {@see Announcement::status()}'s rule.
     *
     * @param  CarbonImmutable  $now  The moment.
     * @return Builder<Announcement>
     */
    private static function notEnded(CarbonImmutable $now): Builder
    {
        return Announcement::query()->select('id')->whereNull('retired_at')->where('ends_at', '>', $now);
    }

    /**
     * The ticks of the current announcements, in the order of their start, then of their row key.
     *
     * @param  list<AnnouncementPin>  $ticks  The ticks of the announcements not ended.
     * @param  array<int, Announcement>  $announcements  Their announcements, by row key.
     * @param  CarbonImmutable  $now  The run's moment.
     * @return list<AnnouncementPin>
     */
    private static function current(array $ticks, array $announcements, CarbonImmutable $now): array
    {
        $current = array_values(array_filter($ticks, static fn (AnnouncementPin $tick): bool => $announcements[$tick->announcement_id]->status($now) === AnnouncementStatus::Current));
        usort($current, static fn (AnnouncementPin $one, AnnouncementPin $other): int => [$announcements[$one->announcement_id]->starts_at, $one->announcement_id] <=> [$announcements[$other->announcement_id]->starts_at, $other->announcement_id]);

        return $current;
    }
}
