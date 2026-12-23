<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Announcements\PinFit;
use App\Enums\Announcements\PinState;
use App\Enums\Announcements\PinWait;
use App\Http\Resources\Announcements\AnnouncementPin as PinResource;
use App\Models\Announcements\Announcement;
use App\Models\Announcements\AnnouncementPin;
use App\Models\Announcements\PinnedDestination;
use App\Models\Integrations\PluginRecord;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\PinText;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * Where announcements stand at the pinned destinations they ticked (MSG-12, P6), worked out at each read
 * and never kept.
 *
 * A state follows from the announcement's status, the holding its tick was taken into and what the
 * destination should hold now ({@see PinText}), the one rule the job that keeps the destinations writes
 * by, so the two never disagree. Scheduled is waiting for its start. Current is failed where its holding
 * failed; else waiting, for room where the destination has none for it, for its plugin where that is off,
 * does not fit or cannot keep it, or for the next run where its part, whole or cut, is not in what was
 * last written there; else shown. Ended is taken down, whether or not it was ever put up. Changed in
 * between is where a person changed its holding before it ended. A page is answered in a fixed number of
 * statements however many it holds.
 */
final readonly class PinStates
{
    /**
     * @param  PinSync  $keeping  Which plugins can keep an announcement in a destination now.
     */
    public function __construct(private PinSync $keeping) {}

    /**
     * The pinned destinations of some announcements, each with where it stands there.
     *
     * @param  list<Announcement>  $announcements  The announcements.
     * @param  CarbonImmutable  $now  The time now.
     * @return array<int, list<PinResource>> By the announcement's row key, in the order the destinations were
     *                                       chosen; none for one with none.
     */
    public function getByAnnouncement(array $announcements, CarbonImmutable $now): array
    {
        if ($announcements === []) {
            return [];
        }
        $ticks = AnnouncementPin::query()->whereIn('announcement_id', array_map(static fn (Announcement $one): int => $one->id, $announcements))->orderBy('id')->get()->all();
        if ($ticks === []) {
            return [];
        }
        $byId = [];
        foreach ($announcements as $announcement) {
            $byId[$announcement->id] = $announcement;
        }
        $holdingKeys = array_values(array_unique(array_filter(array_map(static fn (AnnouncementPin $tick): ?int => $tick->holding_id, $ticks))));
        $holdings = $holdingKeys === [] ? [] : PinnedDestination::query()->whereIn('id', $holdingKeys)->get()->keyBy('id')->all();
        $pluginIds = PluginRecord::query()->whereIn('id', array_values(array_unique(array_map(static fn (AnnouncementPin $tick): int => $tick->plugin_id, $ticks))))->pluck('public_id', 'id')->all();
        $keeping = $this->keeping->keepingPlugins();
        $texts = $this->texts($holdings, $now);

        $answers = [];
        foreach ($ticks as $tick) {
            $pluginId = PublicId::fromText((string) ($pluginIds[$tick->plugin_id] ?? ''));
            if (! $pluginId instanceof PublicId) {
                throw new \LogicException('A pinned destination names its plugin.');
            }
            $announcement = $byId[$tick->announcement_id];
            $holding = $tick->holding_id === null ? null : ($holdings[$tick->holding_id] ?? null);
            [$state, $waitingFor] = self::state($announcement, $holding, $texts[$tick->holding_id ?? 0] ?? null, isset($keeping[$tick->plugin_id]), $now);
            $answers[$tick->announcement_id][] = new PinResource(
                $pluginId,
                $tick->destination,
                $tick->name,
                $state,
                $waitingFor,
                $state === PinState::Failed ? $holding?->failure_reason : null,
                self::changedInBetween($announcement, $holding),
            );
        }

        return $answers;
    }

    /**
     * Where an announcement stands at a destination, and what it waits for.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  ?PinnedDestination  $holding  The holding its tick was taken into; null before one took it in.
     * @param  ?PinText  $text  What the holding's destination should hold now; null where it failed or is closed.
     * @param  bool  $keeping  Whether its plugin can keep an announcement in a destination now.
     * @param  CarbonImmutable  $now  The time now.
     * @return array{0: PinState, 1: ?PinWait}
     */
    private static function state(Announcement $announcement, ?PinnedDestination $holding, ?PinText $text, bool $keeping, CarbonImmutable $now): array
    {
        $status = $announcement->status($now);
        if ($status === AnnouncementStatus::Scheduled) {
            return [PinState::Waiting, PinWait::Start];
        }
        if ($status === AnnouncementStatus::Ended) {
            return [PinState::TakenDown, null];
        }
        if ($holding?->failed_at !== null) {
            return [PinState::Failed, null];
        }
        if ($text !== null && $text->fit($announcement->id) === PinFit::LeftOut) {
            return [PinState::Waiting, PinWait::Room];
        }
        if (! $keeping) {
            return [PinState::Waiting, PinWait::Plugin];
        }
        $part = $text?->part($announcement->id);
        if ($part === null || $holding?->written_text === null || ! str_contains($holding->written_text, $part)) {
            return [PinState::Waiting, PinWait::NextRun];
        }

        return [PinState::Shown, null];
    }

    /**
     * Whether the holding of an announcement's destination was found changed by a person before the announcement
     * ended, by its end or by being retired.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  ?PinnedDestination  $holding  The holding its tick was taken into.
     */
    private static function changedInBetween(Announcement $announcement, ?PinnedDestination $holding): bool
    {
        $changed = $holding?->left_changed_at;

        return $changed !== null && $changed->lessThan($announcement->ends_at) && ($announcement->retired_at === null || $changed->lessThan($announcement->retired_at));
    }

    /**
     * What each open holding, neither failed nor without its text before, should hold now, from the current
     * announcements that ticked its destination: those of the page and any other, read in one statement each.
     *
     * @param  array<int, PinnedDestination>  $holdings  Their holdings, by row key.
     * @param  CarbonImmutable  $now  The time now.
     * @return array<int, PinText> By the holding's row key.
     */
    private function texts(array $holdings, CarbonImmutable $now): array
    {
        $open = array_filter($holdings, static fn (PinnedDestination $holding): bool => $holding->ended_at === null && $holding->failed_at === null && $holding->held_before !== null && $holding->most !== null);
        if ($open === []) {
            return [];
        }
        $destinations = [];
        foreach ($open as $holding) {
            $destinations[$holding->plugin_id.' '.$holding->destination] = $holding;
        }
        $others = AnnouncementPin::query()
            ->whereIn('plugin_id', array_values(array_unique(array_map(static fn (PinnedDestination $holding): int => $holding->plugin_id, $open))))
            ->whereIn('destination', array_values(array_unique(array_map(static fn (PinnedDestination $holding): string => $holding->destination, $open))))
            ->whereIn('announcement_id', Announcement::query()->select('id')->whereNull('retired_at')->where('starts_at', '<=', $now)->where('ends_at', '>', $now))
            ->get()->all();
        $others = array_values(array_filter($others, static fn (AnnouncementPin $tick): bool => isset($destinations[$tick->plugin_id.' '.$tick->destination])));
        $announcements = $others === [] ? [] : Announcement::query()->whereIn('id', array_map(static fn (AnnouncementPin $tick): int => $tick->announcement_id, $others))->get()->keyBy('id')->all();
        $current = [];
        foreach ($others as $tick) {
            $current[$tick->plugin_id.' '.$tick->destination][] = $announcements[$tick->announcement_id];
        }

        $texts = [];
        foreach ($destinations as $key => $holding) {
            $here = $current[$key] ?? [];
            usort($here, static fn (Announcement $one, Announcement $other): int => [$one->starts_at, $one->id] <=> [$other->starts_at, $other->id]);
            $texts[$holding->id] = PinText::of((string) $holding->held_before, array_map(static fn (Announcement $one): array => ['id' => $one->id, 'short' => AnnouncementText::short($one->title, $one->body)], $here), (int) $holding->most);
        }

        return $texts;
    }
}
