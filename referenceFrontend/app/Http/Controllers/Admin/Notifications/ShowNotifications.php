<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiPool;
use App\ApiClient\NotificationGroup;
use App\ApiClient\NotificationList as Notifications;
use App\ApiClient\PendingCall;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\NotificationGroupSwitch;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The catalogue of notifications (docs/design.md NTF-1, MSG-2), by `listNotifications`, a page at a
 * time, under the list's bar (docs/design.md ADM-1, {@see NotificationList}): the search, Group and Status
 * from the start, and the built-in views On and Off. Each row says the hook that triggers it, who is told,
 * the channels it may use, when it goes and whether the person can turn it off, and opens the notification's
 * own page with the list's address, so the page steps through the list.
 *
 * Each notification is on or off for the whole organization (NTF-1, MIG-42), and the list says which. Above
 * the list stands each group of notifications with its state, read from one read of the list filtered by the
 * group, the four sent together with the page's own ({@see NotificationGroupSwitch}): On where every
 * notification of it that has a switch is on, Off and that nothing in the group is sent to anyone where none
 * is, and how many are on otherwise; with Enable all where some are off and Disable all where some are on
 * ({@see EnableNotificationGroup}, {@see DisableNotificationGroup}), which redraw the groups and the list in
 * place ({@see self::GROUPS_AND_LIST}).
 */
final readonly class ShowNotifications
{
    /** The part that holds the groups and their switches. */
    public const string GROUPS = 'notificationGroups';

    /** The parts a group's Enable all or Disable all redraws: the groups, and the list that says which are on. */
    public const string GROUPS_AND_LIST = self::GROUPS.' notificationsList';

    /** The most notifications of a group read at once: the most a page of the API holds, more than any group has. */
    private const int MOST_OF_A_GROUP = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  NotificationList  $notifications  The list's call to the API.
     * @param  ListRegistry  $lists  The list's declaration.
     * @param  ListBars  $bars  The list's bar.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private NotificationList $notifications,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the bar's search and filters and the cursor in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(NotificationList::ROUTE, NotificationList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $listRead = $this->notifications->ask($query);
        $groupReads = $this->access->mayCall(NotificationList::OPERATION) ? array_map(
            fn (NotificationGroup $group): PendingCall => $this->pool->listNotifications(group: $group, limit: self::MOST_OF_A_GROUP),
            NotificationGroupSwitch::ORDER,
        ) : null;
        $answer = $listRead->answer();
        if (! $answer instanceof Notifications) {
            return $this->responses->unreadable($answer, 'listNotifications', 'Notifications');
        }

        return $this->views->make('admin.notifications.index', [
            'notifications' => $answer->items,
            'listPage' => $answer,
            'bar' => $bar,
            'kept' => $query->withoutPage(),
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'groups' => array_map(
                static function (NotificationGroup $group, int $at) use ($groupReads): NotificationGroupSwitch {
                    $read = $groupReads === null ? null : $groupReads[$at]->answer();

                    return NotificationGroupSwitch::of($group, $read instanceof Notifications ? $read->items : null);
                },
                NotificationGroupSwitch::ORDER,
                array_keys(NotificationGroupSwitch::ORDER),
            ),
        ]);
    }
}
