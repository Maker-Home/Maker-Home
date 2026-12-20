<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Notifications;

use App\ApiClient\ApiPool;
use App\ApiClient\NotificationGroup;
use App\ApiClient\NotificationList as Notifications;
use App\ApiClient\PendingCall;
use App\ApiClient\Setting;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\IntegrationScreenResponses;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Admin\NotificationGroupSwitch;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * The catalogue of notifications (docs/design.md NTF-1, MSG-2), by `listNotifications`, a page at a
 * time: each with the hook that triggers it, who is told, the channels it may use, when it goes and
 * whether the person can turn it off. Each opens the notification's own page with the list's address
 * ({@see NotificationList}), so the page steps through the list.
 *
 * Above the list stands each group of notifications with its switch for the whole organization (NTF-1,
 * MIG-42), read by `readSetting` where the person may read settings: On, or Off and that nothing in the group
 * is sent to anyone, with Enable or Disable ({@see SwitchNotificationGroup}), which redraws the groups in place
 * ({@see self::GROUPS}). A person who may not read the switches is shown the groups with no state, and the
 * act drawn disabled.
 */
final readonly class ShowNotifications
{
    /** The part that holds the groups and their switches. */
    public const string GROUPS = 'notificationGroups';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  Factory  $views  Blade.
     * @param  IntegrationScreenResponses  $responses  A refused read as a page.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  ListRegistry  $lists  The list's declaration.
     * @param  ListBars  $bars  The list's address, which each row's link carries.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private Factory $views,
        private IntegrationScreenResponses $responses,
        private UrlGenerator $urls,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with `cursor` in its query.
     */
    public function __invoke(Request $request): View|Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(NotificationList::ROUTE, NotificationList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $switches = $this->access->mayCall('readSetting') ? array_map(
            fn (NotificationGroup $group): PendingCall => $this->pool->readSetting(NotificationGroupSwitch::settingKey($group)),
            NotificationGroupSwitch::ORDER,
        ) : null;
        $answer = $this->pool->listNotifications($query->get(ListDeclaration::CURSOR), returnTotalSize: true)->answer();
        if (! $answer instanceof Notifications) {
            return $this->responses->unreadable($answer, 'listNotifications', 'Notifications');
        }

        return $this->views->make('admin.notifications.index', [
            'notifications' => $answer->items,
            'listPage' => $answer,
            'firstPage' => $this->urls->route('admin.notifications'),
            'previousPage' => $answer->previousCursor === null ? null : $this->urls->route('admin.notifications', ['cursor' => $answer->previousCursor]),
            'nextPage' => $answer->nextCursor === null ? null : $this->urls->route('admin.notifications', ['cursor' => $answer->nextCursor]),
            'from' => $this->bars->from($list, $query),
            'groups' => array_map(
                static function (NotificationGroup $group, int $at) use ($switches): NotificationGroupSwitch {
                    $setting = $switches === null ? null : $switches[$at]->answer();

                    return new NotificationGroupSwitch($group, $setting instanceof Setting ? $setting : null);
                },
                NotificationGroupSwitch::ORDER,
                array_keys(NotificationGroupSwitch::ORDER),
            ),
        ]);
    }
}
