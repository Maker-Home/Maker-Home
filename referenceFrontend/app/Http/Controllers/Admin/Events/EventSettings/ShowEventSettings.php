<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events\EventSettings;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\Http\Controllers\Admin\Events\EventTermsDefaults;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/eventSettings`: the Event settings page (docs/design.md ADM-21, EVT-7, readSetting), what every
 * course and event follows unless its own form sets otherwise. Its first card, Registration and cancellation,
 * draws the four settings of the terms ({@see EventTermsDefaults::SETTINGS}) as the forms' table does: when
 * registration closes, until when a person can switch pricing level and until when a cancel gives back
 * everything, each a time before the start, and the cancellation fee after that deadline, a percent. Its Save
 * sends each setting changed (SaveEventTerms) and redraws the card in place. Its second card, Reviews, draws
 * the setting whether a course's classes ask their attendees for a review ({@see EventTermsDefaults::REVIEWS}),
 * with a Save of its own (SaveEventReviews). Every field and Save is drawn disabled for a person who may not
 * change settings. It reads the five settings together.
 */
final readonly class ShowEventSettings
{
    /** The card of the terms, which its Save redraws. */
    public const string TERMS = 'eventTerms';

    /** The card of reviews, which its Save redraws. */
    public const string REVIEWS = 'eventReviews';

    /** The page's title. */
    public const string TITLE = 'Event settings';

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
     * The page.
     */
    public function __invoke(): Response
    {
        $this->access->token();
        $asked = [];
        foreach (EventTermsDefaults::SETTINGS as $field => $key) {
            $asked[$field] = $this->pool->readSetting($key);
        }
        $reviewsCall = $this->pool->readSetting(EventTermsDefaults::REVIEWS);
        $settings = [];
        foreach ($asked as $field => $call) {
            $setting = $call->answer();
            if ($setting instanceof Refusal) {
                return $this->pages->refusedPage($setting, 'readSetting', self::TITLE);
            }
            $settings[$field] = $setting;
        }
        $reviews = $reviewsCall->answer();
        if ($reviews instanceof Refusal) {
            return $this->pages->refusedPage($reviews, 'readSetting', self::TITLE);
        }

        return new Response($this->views->make('admin.events.eventSettings.index', [
            'settings' => $settings,
            'values' => array_map(static fn (Setting $setting): ?int => is_int($setting->value) ? $setting->value : null, $settings),
            'reviews' => $reviews,
            'maySet' => $this->access->mayCall('setSetting'),
        ])->render());
    }
}
