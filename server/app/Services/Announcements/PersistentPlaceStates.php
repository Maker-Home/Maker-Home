<?php

declare(strict_types=1);

namespace App\Services\Announcements;

use App\Enums\Announcements\AnnouncementStatus;
use App\Enums\Announcements\PersistentPlaceFit;
use App\Enums\Announcements\PersistentPlaceState;
use App\Enums\Announcements\PersistentPlaceWait;
use App\Http\Resources\Announcements\AnnouncementPersistentPlace as PlaceResource;
use App\Models\Announcements\Announcement;
use App\Models\Announcements\AnnouncementPersistentPlace;
use App\Models\Announcements\PersistentPlaceHolding;
use App\Models\Integrations\PluginRecord;
use App\Support\Announcements\AnnouncementText;
use App\Support\Announcements\PersistentPlaceText;
use App\Support\PublicId;
use Carbon\CarbonImmutable;

/**
 * Where announcements stand at the persistent places they ticked (docs/design.md MSG-12, P6), worked out at
 * each read and never kept: from each one's status, the holding its tick was taken into, and what the place
 * should hold now ({@see PersistentPlaceText}), the one rule the job that keeps the places writes by. A page
 * is answered in a fixed number of statements however many it holds.
 *
 * - Scheduled: waiting for its start.
 * - Current: failed where its holding failed; else waiting for room where the place has none for it, for
 *   its plugin where that is off, does not fit or cannot keep it, or for the next run where its part, whole
 *   or cut, is not in what was last written there; else shown.
 * - Ended: taken down, whether or not it was ever put up.
 *
 * It was changed in between where its holding was found changed by a person before it ended.
 */
final readonly class PersistentPlaceStates
{
    /**
     * @param  PersistentPlaceSync  $keeping  Which plugins can keep an announcement in a place now.
     */
    public function __construct(private PersistentPlaceSync $keeping) {}

    /**
     * The persistent places of some announcements, each with where it stands there.
     *
     * @param  list<Announcement>  $announcements  The announcements.
     * @param  CarbonImmutable  $now  The time now.
     * @return array<int, list<PlaceResource>> By the announcement's row key, in the order the places were chosen; none for one with none.
     */
    public function getByAnnouncement(array $announcements, CarbonImmutable $now): array
    {
        if ($announcements === []) {
            return [];
        }
        $ticks = AnnouncementPersistentPlace::query()->whereIn('announcement_id', array_map(static fn (Announcement $one): int => $one->id, $announcements))->orderBy('id')->get()->all();
        if ($ticks === []) {
            return [];
        }
        $byId = [];
        foreach ($announcements as $announcement) {
            $byId[$announcement->id] = $announcement;
        }
        $holdingKeys = array_values(array_unique(array_filter(array_map(static fn (AnnouncementPersistentPlace $tick): ?int => $tick->holding_id, $ticks))));
        $holdings = $holdingKeys === [] ? [] : PersistentPlaceHolding::query()->whereIn('id', $holdingKeys)->get()->keyBy('id')->all();
        $pluginIds = PluginRecord::query()->whereIn('id', array_values(array_unique(array_map(static fn (AnnouncementPersistentPlace $tick): int => $tick->plugin_id, $ticks))))->pluck('public_id', 'id')->all();
        $keeping = $this->keeping->keepingPlugins();
        $texts = $this->texts($holdings, $now);

        $answers = [];
        foreach ($ticks as $tick) {
            $pluginId = PublicId::fromText((string) ($pluginIds[$tick->plugin_id] ?? ''));
            if (! $pluginId instanceof PublicId) {
                throw new \LogicException('A persistent place names its plugin.');
            }
            $announcement = $byId[$tick->announcement_id];
            $holding = $tick->holding_id === null ? null : ($holdings[$tick->holding_id] ?? null);
            [$state, $waitingFor] = self::state($announcement, $holding, $texts[$tick->holding_id ?? 0] ?? null, isset($keeping[$tick->plugin_id]), $now);
            $answers[$tick->announcement_id][] = new PlaceResource(
                $pluginId,
                $tick->place,
                $tick->name,
                $state,
                $waitingFor,
                $state === PersistentPlaceState::Failed ? $holding?->failure_reason : null,
                self::changedInBetween($announcement, $holding),
            );
        }

        return $answers;
    }

    /**
     * Where an announcement stands at a place, and what it waits for.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  ?PersistentPlaceHolding  $holding  The holding its tick was taken into; null before one took it in.
     * @param  ?PersistentPlaceText  $text  What the holding's place should hold now; null where it failed or is closed.
     * @param  bool  $keeping  Whether its plugin can keep an announcement in a place now.
     * @param  CarbonImmutable  $now  The time now.
     * @return array{0: PersistentPlaceState, 1: ?PersistentPlaceWait}
     */
    private static function state(Announcement $announcement, ?PersistentPlaceHolding $holding, ?PersistentPlaceText $text, bool $keeping, CarbonImmutable $now): array
    {
        $status = $announcement->status($now);
        if ($status === AnnouncementStatus::Scheduled) {
            return [PersistentPlaceState::Waiting, PersistentPlaceWait::Start];
        }
        if ($status === AnnouncementStatus::Ended) {
            return [PersistentPlaceState::TakenDown, null];
        }
        if ($holding?->failed_at !== null) {
            return [PersistentPlaceState::Failed, null];
        }
        if ($text !== null && $text->fit($announcement->id) === PersistentPlaceFit::LeftOut) {
            return [PersistentPlaceState::Waiting, PersistentPlaceWait::Room];
        }
        if (! $keeping) {
            return [PersistentPlaceState::Waiting, PersistentPlaceWait::Plugin];
        }
        $part = $text?->part($announcement->id);
        if ($part === null || $holding?->written_text === null || ! str_contains($holding->written_text, $part)) {
            return [PersistentPlaceState::Waiting, PersistentPlaceWait::NextRun];
        }

        return [PersistentPlaceState::Shown, null];
    }

    /**
     * Whether the holding of an announcement's place was found changed by a person before the announcement
     * ended, by its end or by being retired.
     *
     * @param  Announcement  $announcement  The announcement.
     * @param  ?PersistentPlaceHolding  $holding  The holding its tick was taken into.
     */
    private static function changedInBetween(Announcement $announcement, ?PersistentPlaceHolding $holding): bool
    {
        $changed = $holding?->left_changed_at;

        return $changed !== null && $changed->lessThan($announcement->ends_at) && ($announcement->retired_at === null || $changed->lessThan($announcement->retired_at));
    }

    /**
     * What each open holding, neither failed nor without its text before, should hold now, from the current
     * announcements that ticked its place: those of the page and any other, read in one statement each.
     *
     * @param  array<int, PersistentPlaceHolding>  $holdings  Their holdings, by row key.
     * @param  CarbonImmutable  $now  The time now.
     * @return array<int, PersistentPlaceText> By the holding's row key.
     */
    private function texts(array $holdings, CarbonImmutable $now): array
    {
        $open = array_filter($holdings, static fn (PersistentPlaceHolding $holding): bool => $holding->ended_at === null && $holding->failed_at === null && $holding->held_before !== null && $holding->most !== null);
        if ($open === []) {
            return [];
        }
        $places = [];
        foreach ($open as $holding) {
            $places[$holding->plugin_id.' '.$holding->place] = $holding;
        }
        $others = AnnouncementPersistentPlace::query()
            ->whereIn('plugin_id', array_values(array_unique(array_map(static fn (PersistentPlaceHolding $holding): int => $holding->plugin_id, $open))))
            ->whereIn('place', array_values(array_unique(array_map(static fn (PersistentPlaceHolding $holding): string => $holding->place, $open))))
            ->whereIn('announcement_id', Announcement::query()->select('id')->whereNull('retired_at')->where('starts_at', '<=', $now)->where('ends_at', '>', $now))
            ->get()->all();
        $others = array_values(array_filter($others, static fn (AnnouncementPersistentPlace $tick): bool => isset($places[$tick->plugin_id.' '.$tick->place])));
        $announcements = $others === [] ? [] : Announcement::query()->whereIn('id', array_map(static fn (AnnouncementPersistentPlace $tick): int => $tick->announcement_id, $others))->get()->keyBy('id')->all();
        $current = [];
        foreach ($others as $tick) {
            $current[$tick->plugin_id.' '.$tick->place][] = $announcements[$tick->announcement_id];
        }

        $texts = [];
        foreach ($places as $key => $holding) {
            $here = $current[$key] ?? [];
            usort($here, static fn (Announcement $one, Announcement $other): int => [$one->starts_at, $one->id] <=> [$other->starts_at, $other->id]);
            $texts[$holding->id] = PersistentPlaceText::of((string) $holding->held_before, array_map(static fn (Announcement $one): array => ['id' => $one->id, 'short' => AnnouncementText::short($one->title, $one->body)], $here), (int) $holding->most);
        }

        return $texts;
    }
}
