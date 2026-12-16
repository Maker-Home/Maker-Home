<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Violations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/violation-types/thresholds`: Save of the form of the two thresholds (docs/design.md VIO-1, OPS-9,
 * setSetting), each a setting of its own sent only where it was typed otherwise than the form was drawn with,
 * with that setting's version tag, each asking a reauthentication as every setting does. The ending threshold
 * is never below the suspension one as stored, so where the new suspension threshold is above the ending one
 * as it stands, the ending one goes first; otherwise the suspension one does. A field that is not a whole
 * number is refused beside it with nothing sent. A refusal with nothing saved comes back to the form in the
 * server's words; one after the first was saved says so. Saved, it redraws the card Thresholds.
 */
final readonly class SaveThresholds
{
    /** The form's name on its page. */
    public const string FORM = 'violationThresholds';

    /** The fields, each by the setting it sets. */
    public const array FIELDS = [ViolationThresholds::SUSPEND => 'suspendAtPoints', ViolationThresholds::END => 'endAtPoints'];

    /** The hidden fields of the values as the form drew them. */
    public const array DRAWN = [ViolationThresholds::SUSPEND => 'drawnSuspendAtPoints', ViolationThresholds::END => 'drawnEndAtPoints'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The types' page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  RefusalsForPeople  $refusals  A refusal after the first was saved, as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send what changed.
     *
     * @param  Request  $request  The form, with each threshold, the values it was drawn with and each setting's tag.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $form = $this->urls->route('admin.violationTypes.thresholds');
        if ($this->access->knownNotPermitted('setSetting')) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        $typed = [];
        $faults = [];
        foreach (self::FIELDS as $setting => $field) {
            $text = trim(FormInput::text($request, $field));
            $points = FormInput::wholeNumberOf($text);
            if ($points === null) {
                $faults[$field] = 'Enter a whole number of points from 1 to 100.';

                continue;
            }
            if ($text !== trim(FormInput::text($request, self::DRAWN[$setting]))) {
                $typed[$setting] = $points;
            }
        }
        if ($faults !== []) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was saved. Each threshold is a whole number of points.', $faults), self::FORM, $form);
        }
        if ($typed === []) {
            return $this->outcome->done($request, $this->urls->route(ViolationTypeList::ROUTE), 'Nothing changed');
        }
        $endNow = FormInput::wholeNumberOf(trim(FormInput::text($request, self::DRAWN[ViolationThresholds::END])));
        if (isset($typed[ViolationThresholds::SUSPEND]) && $endNow !== null && $typed[ViolationThresholds::SUSPEND] > $endNow) {
            $typed = array_reverse($typed, true);
        }
        $saved = 0;
        foreach ($typed as $setting => $points) {
            $etag = RecordTags::sent($request, $setting);
            if ($etag === null) {
                return $this->outcome->untagged($request, 'setSetting', self::FORM, $form);
            }
            $set = $this->api->setSetting($setting, new SetSettingRequest($points), $etag);
            if ($set instanceof Refusal) {
                return $saved === 0
                    ? $this->outcome->refused($request, $set, 'setSetting', self::FORM, $form, ['settingKey' => $setting])
                    : $this->outcome->partlyDone($request, $this->refusals->forPerson($set, 'setSetting'), self::FORM, $form, SeveralCallSave::OTHERS_SAVED, false);
            }
            $saved++;
        }

        return $this->outcome->shown($request, $this->urls->route(ViolationTypeList::ROUTE), ListViolationTypes::THRESHOLDS);
    }
}
