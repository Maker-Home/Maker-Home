<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\EventSettings;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Sessions\EventSettingCards;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/eventSettings` and `GET /admin/eventSettings/everyEvent`: the two tabs of the Event settings
 * page (docs/design.md ADM-21, EVT-7, readSetting), each a page of its own address, switched in place. The
 * tab Defaults holds what every program and session follows unless its own form sets otherwise; the tab Every
 * class and event the settings no program or session changes. Each tab draws its cards under their subjects
 * ({@see EventSettingCards}) in one form with one Save (SaveEventSettings), every field and Save drawn
 * disabled for a person who may not change settings. It reads every setting of the tab together.
 */
final readonly class ShowEventSettings
{
    /** The page's title. */
    public const string TITLE = 'Event settings';

    /** @var array<string, string> What each tab says, by tab. */
    public const array TABS = [EventSettingCards::DEFAULTS => 'Defaults', EventSettingCards::EVERY_EVENT => 'Every class and event'];

    /** @var array<string, string> The line that stands first in each tab's panel, by tab. */
    public const array LINES = [
        EventSettingCards::DEFAULTS => 'What every program and session follows unless its own page sets otherwise.',
        EventSettingCards::EVERY_EVENT => 'These apply to every class and event. No program or session changes them.',
    ];

    /** The words of a control drawn disabled for a person who may not change settings. */
    public const string NO_PERMISSION = 'You need the permission to change settings.';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private CurrentPerson $access,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * One tab of the page.
     *
     * @param  string  $tab  {@see EventSettingCards::DEFAULTS} or {@see EventSettingCards::EVERY_EVENT}, as its route says.
     */
    public function __invoke(string $tab): Response
    {
        $this->access->token();
        $calls = [];
        foreach (EventSettingCards::keys($tab) as $key) {
            $calls[$key] = $this->pool->readSetting($key);
        }
        $cardSettings = [];
        foreach ($calls as $key => $call) {
            $setting = $call->answer();
            if ($setting instanceof Refusal) {
                return $this->pages->refusedPage($setting, 'readSetting', self::TITLE);
            }
            $cardSettings[$key] = $setting;
        }

        return new Response($this->views->make('admin.sessions.eventSettings.index', [
            'tab' => $tab,
            'cardSettings' => $cardSettings,
            'maySet' => $this->access->mayCall('setSetting'),
        ])->render());
    }
}
