<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Home;

use App\ApiClient\ApiPool;
use App\ApiClient\MetricList;
use App\ApiClient\OrganizationDetail;
use App\ApiClient\PendingCall;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\TaskListKey;
use App\ApiClient\TaskListList;
use App\ApiClient\TaskListSummary;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Home\Changelog;
use App\Support\Admin\Home\ChangelogDay;
use App\Support\Admin\Home\HomeCard;
use App\Support\Admin\Home\HomeNumber;
use App\Support\Admin\Home\HomeNumbers;
use App\Support\Admin\Home\HomeShortcut;
use App\Support\Admin\Home\HomeShortcuts;
use App\Support\Admin\Home\HomeTile;
use App\Support\Admin\Home\MetricShown;
use App\Support\Admin\HowLongAgo;
use App\Support\Admin\TaskListWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /admin`: the admin's home, in four bands (docs/design.md QUE-1, D262, R582). Under the head,
 * which says the day and how many things need attention, come the shortcuts, every one registered
 * ({@see HomeShortcuts}): a link each, drawn disabled where the person may not make the call its page
 * reads by, as the read of who is calling answers (docs/codingStandards.md, Pages). Then, under the heading
 * Needs Attention, a card for each thing that waits for a person and nothing for what does not: the
 * organization's details nobody has set, for a person who may see the settings, as readOrganization
 * answers them; then each task list given to a role the person holds that has items now (listTaskLists, its rows
 * marked `yours`, read as
 * one page of the largest size), in the list's order, with when its oldest began. With no card the band
 * is not drawn, and the head says nothing needs attention. Last the numbers to watch, a tile for each
 * metric listMetrics gives of the tiles whose operations the person may call ({@see HomeNumbers}). Then
 * What's new: the changes of the last days marked as news, a heading for each day, read from the band's
 * one file ({@see Changelog}), and not drawn where it holds none.
 *
 * So the page makes four calls at most, and none for What's new: the frame's reads of who is calling and of the organization, the
 * task lists and the metrics, and the metrics are not asked where the person may see none. A refusal for
 * want of a permission draws no band; any other is shown in its band in the API's words, and a refusal of
 * the task lists answers the page with that refusal's status ({@see AdminResponses::statusOf()}). A task list key
 * this frontend's client does not know, which a newer server may list, is a card that leads nowhere,
 * since its page cannot be opened here.
 */
final readonly class ShowHome
{
    /** The setting that holds each detail of the organization, as the server declares them. */
    public const array DETAIL_SETTINGS = ['name' => 'organizationName', 'timeZone' => 'organizationTimeZone', 'currency' => 'organizationCurrency'];

    /** Each detail of the organization as a page names it. */
    public const array DETAIL_WORDS = ['name' => 'Name', 'timeZone' => 'Time zone', 'currency' => 'Currency'];

    /** How many task lists, or metrics, are read: one page, as large as a list gives. */
    public const int ONE_PAGE = 200;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $person  What the person may do.
     * @param  OrganizationTime  $organization  The organization's details and its time zone.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  HomeShortcuts  $shortcuts  The shortcuts.
     * @param  HomeNumbers  $numbers  The tiles of the numbers to watch.
     * @param  Changelog  $changelog  What's new, from its file.
     * @param  ClockInterface  $clock  The time now.
     * @param  UrlGenerator  $urls  Makes the addresses the page leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $person,
        private OrganizationTime $organization,
        private RefusalsForPeople $refusals,
        private HomeShortcuts $shortcuts,
        private HomeNumbers $numbers,
        private Changelog $changelog,
        private ClockInterface $clock,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $mayCall = fn (string $operationId): bool => $this->person->mayCall($operationId);
        // Who is calling first, alone; then the task lists and the metrics with the organization, together.
        $this->person->token();
        $taskLists = $this->pool->listTaskLists(null, self::ONE_PAGE);
        [$numbers, $metrics] = $this->askTiles($mayCall);
        $now = \DateTimeImmutable::createFromInterface($this->clock->now())->setTimezone($this->organization->zone());
        $today = $now->format('Y-m-d');

        $setUp = $this->setUpCard();
        [$taskListCards, $taskListsRefusal] = $this->taskListCards($now, $taskLists);
        [$tiles, $numbersRefusal] = $this->tiles($numbers, $metrics);

        return new Response($this->views->make('admin.home.index', [
            'weekday' => $now->format('l'),
            'shortcuts' => array_map(fn (HomeShortcut $shortcut): array => ['label' => $shortcut->label, 'routeName' => $shortcut->routeName, 'href' => $shortcut->href($this->urls, $today), 'icon' => $shortcut->icon, 'modal' => $shortcut->modal, 'operation' => $shortcut->operation], $this->shortcuts->all()),
            'cards' => $setUp === null ? $taskListCards : [$setUp, ...$taskListCards],
            'taskListsRefusal' => $taskListsRefusal,
            'tiles' => $tiles,
            'numbersRefusal' => $numbersRefusal,
            'whatsNew' => array_map(fn (ChangelogDay $day): array => ['day' => $this->organization->showDay(new \DateTimeImmutable($day->day, $this->organization->zone())), 'entries' => $day->entries], $this->changelog->days()),
        ])->render(), $taskListsRefusal === null ? 200 : AdminResponses::statusOf($taskListsRefusal));
    }

    /**
     * The card of the organization's details nobody has set, for a person who may see the settings.
     */
    private function setUpCard(): ?HomeCard
    {
        $organization = $this->organization->organization();
        if ($organization === null || $organization->notSet === [] || ! $this->person->mayCall('readSetting')) {
            return null;
        }
        $known = [];
        foreach ($organization->notSet as $detail) {
            $value = $detail instanceof OrganizationDetail ? $detail->value : $detail;
            if (isset(self::DETAIL_SETTINGS[$value])) {
                $known[] = $value;
            }
        }
        if ($known === []) {
            return null;
        }
        $count = count($known);

        return new HomeCard(
            'setUp',
            $count,
            $count === 1 ? 'Organization detail is not set' : 'Organization details are not set',
            implode(', ', array_map(static fn (string $detail): string => self::DETAIL_WORDS[$detail], $known)),
            $this->urls->route('admin.settings.show', ['settingKey' => self::DETAIL_SETTINGS[$known[0]]]),
        );
    }

    /**
     * A card for each task list of the person's that holds something, in the list's order.
     *
     * @param  \DateTimeImmutable  $now  The time now.
     * @param  PendingCall<TaskListList>  $asked  The task lists, asked.
     * @return array{0: list<HomeCard>, 1: ?ShownRefusal} The cards, and the refusal to show in the band;
     *                                                    none where the person works no task list.
     */
    private function taskListCards(\DateTimeImmutable $now, PendingCall $asked): array
    {
        $taskLists = $asked->answer();
        if ($taskLists instanceof Refusal) {
            $shown = $this->refusals->forPerson($taskLists, 'listTaskLists');

            return [[], $taskLists->error->code === RefusalCode::PermissionMissing->value ? null : $shown];
        }
        $cards = [];
        foreach ($taskLists->items as $taskList) {
            // A task list given for its settings alone is not the person's to work.
            if ($taskList->count < 1 || ! $taskList->yours) {
                continue;
            }
            $cards[] = $this->cardOf($taskList, $now);
        }

        return [$cards, null];
    }

    /**
     * The card of one task list that holds something.
     *
     * @param  TaskListSummary  $taskList  The task list, as listTaskLists answers it.
     * @param  \DateTimeImmutable  $now  The time now.
     */
    private function cardOf(TaskListSummary $taskList, \DateTimeImmutable $now): HomeCard
    {
        $key = $taskList->key instanceof TaskListKey ? $taskList->key->value : $taskList->key;
        $line = '';
        if ($taskList->oldestSince !== null) {
            $ago = lcfirst(HowLongAgo::of($taskList->oldestSince, $now));
            $line = $taskList->count === 1 ? 'From '.$ago : 'The oldest is from '.$ago;
        }

        return new HomeCard(
            $key,
            $taskList->count,
            TaskListWords::title($taskList->key, $taskList->count),
            $line,
            $taskList->key instanceof TaskListKey ? $this->urls->route('admin.taskLists.show', ['taskListKey' => $key]) : null,
        );
    }

    /**
     * The tiles of the numbers to watch the person may be shown, those whose operations they may call, with
     * the metrics they draw asked once, and only where the person may call listMetrics and some tile.
     *
     * @param  \Closure(string): bool  $mayCall  Whether the person may call an operation, by its id.
     * @return array{0: list<HomeNumber>, 1: ?PendingCall<MetricList>} The tiles, and their metrics asked; none asked where no tile is shown.
     */
    private function askTiles(\Closure $mayCall): array
    {
        if (! $mayCall('listMetrics')) {
            return [[], null];
        }
        $numbers = $this->numbers->for($mayCall);
        if ($numbers === []) {
            return [[], null];
        }
        $keys = [];
        foreach ($numbers as $number) {
            foreach ($number->keys() as $key) {
                $keys[$key] = $key;
            }
        }

        return [$numbers, $this->pool->listMetrics(implode(',', array_values($keys)), null, self::ONE_PAGE)];
    }

    /**
     * The tiles of the numbers to watch, of the metrics listMetrics gives.
     *
     * @param  list<HomeNumber>  $numbers  The tiles the person may be shown.
     * @param  ?PendingCall<MetricList>  $asked  Their metrics, asked; null where none was.
     * @return array{0: list<HomeTile>, 1: ?ShownRefusal} The tiles, and the refusal to show in the band.
     */
    private function tiles(array $numbers, ?PendingCall $asked): array
    {
        if ($asked === null) {
            return [[], null];
        }
        $metrics = $asked->answer();
        if ($metrics instanceof Refusal) {
            $shown = $this->refusals->forPerson($metrics, 'listMetrics');

            return [[], $metrics->error->code === RefusalCode::PermissionMissing->value ? null : $shown];
        }

        return [$this->tilesOf($numbers, $metrics), null];
    }

    /**
     * The tiles drawn of the metrics given: one for each tile whose own metric was given, leading where
     * its own metric says, and with its part and whole where that metric counts a part of a whole above
     * nothing.
     *
     * @param  list<HomeNumber>  $numbers  The tiles the person may be shown.
     * @param  MetricList  $metrics  What listMetrics gave.
     * @return list<HomeTile>
     */
    private function tilesOf(array $numbers, MetricList $metrics): array
    {
        $given = [];
        foreach ($metrics->items as $metric) {
            $given[$metric->key] = $metric;
        }
        $tiles = [];
        foreach ($numbers as $number) {
            $metric = $given[$number->metricKey] ?? null;
            if ($metric === null) {
                continue;
            }
            $second = $number->secondKey === null ? null : ($given[$number->secondKey] ?? null);
            $tiles[] = new HomeTile(
                $metric->key,
                $metric->name,
                MetricShown::of($metric),
                $second !== null && $number->secondLine !== null ? ($number->secondLine)($second) : null,
                $number->href($this->urls, $metric),
                $metric->total !== null && $metric->total > 0 ? [$metric->value, $metric->total] : null,
            );
        }

        return $tiles;
    }
}
