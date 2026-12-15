<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events\EventSettings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetSettingRequest;
use App\Http\Controllers\Admin\Events\EventTermsDefaults;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/eventSettings/reviews`: Save of the card Reviews of the Event settings page (docs/design.md
 * ADM-21, EVT-47, setSetting): the switch Ask attendees for a review, the setting `classReviewsAsked`
 * ({@see EventTermsDefaults::REVIEWS}), which every course that states nothing of its own follows. It is sent
 * only where it was switched otherwise than the card was drawn with, with the setting's version tag, asking a
 * reauthentication as every setting does. A refusal comes back above the card in the server's words. Saved,
 * it redraws the card.
 */
final readonly class SaveEventReviews
{
    /** The form's name on its page. */
    public const string FORM = 'eventReviews';

    /** The switch, `1` or `0` after a hidden `0`. */
    public const string ASKED = 'classReviewsAsked';

    /** The hidden value of the switch as the card drew it, `1` or `0`. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send the switch where it changed.
     *
     * @param  Request  $request  The form, with the switch, the value it was drawn with and the setting's tag.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('admin.eventSettings.index');
        if ($this->access->knownNotPermitted('setSetting')) {
            return $this->outcome->notPermitted($request, self::FORM, $page);
        }
        $asked = FormInput::text($request, self::ASKED) === '1';
        if (FormInput::text($request, self::DRAWN) === ($asked ? '1' : '0')) {
            return $this->outcome->done($request, $page, 'Nothing changed');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'setSetting', self::FORM, $page);
        }
        $set = $this->api->setSetting(EventTermsDefaults::REVIEWS, new SetSettingRequest($asked), $etag);
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, $set, 'setSetting', self::FORM, $page, ['settingKey' => EventTermsDefaults::REVIEWS]);
        }

        return $this->outcome->done($request, $page, 'Event settings saved');
    }
}
