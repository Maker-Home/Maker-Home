<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events\EventSettings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\Http\Controllers\Admin\Events\EventTermsDefaults;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\TermsForm;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\TimeBefore;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/eventSettings/terms`: Save of the card Registration and cancellation of the Event settings page
 * (docs/design.md ADM-21, EVT-7, EVT-44, setSetting): when registration closes, until when a person can switch
 * pricing level and until when a cancel gives back everything, each typed as hours or days before the start
 * and sent as whole hours, and the cancellation fee after that deadline, a whole percent. Each is required
 * but the switch of pricing level, which left empty allows no switching, sent as -1
 * ({@see EventTermsDefaults::NO_CHANGE}), since a setting holds no null. Each is a setting of its own, sent only where
 * it was typed otherwise than the card was drawn with, in the card's order, with that setting's version tag,
 * each asking a reauthentication as every setting does. A field left empty, or one that is not a whole number,
 * is refused beside it with nothing sent; the range is the server's to say. A refusal with nothing saved comes
 * back above the card in the server's words, with what was typed kept; one after the first was saved
 * says so. Saved, it redraws the card.
 */
final readonly class SaveEventTerms
{
    /** The form's name on its page. */
    public const string FORM = 'eventTerms';

    /** The hidden group of the values as the card drew them, by field. */
    public const string DRAWN = 'drawn';

    /** What a person is told of a field left empty. */
    public const string NEEDED = 'Enter a number.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page.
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
     * @param  Request  $request  The form, with each field, the values it was drawn with and each setting's tag.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('admin.eventSettings.index');
        if ($this->access->knownNotPermitted('setSetting')) {
            return $this->outcome->notPermitted($request, self::FORM, $page);
        }
        $drawn = FormInput::group($request, self::DRAWN);
        $typed = [];
        $faults = [];
        foreach (EventTermsDefaults::SETTINGS as $field => $key) {
            $value = $field === TermsForm::FEE ? self::percent($request) : TimeBefore::hours($request, $field);
            $value = is_string($value) && $field !== TermsForm::FEE ? TermsForm::NOT_WHOLE : $value;
            $value = $value === null && $field === TermsForm::CHANGE ? EventTermsDefaults::NO_CHANGE : $value;
            if (! is_int($value)) {
                $faults[$field] = $value ?? self::NEEDED;

                continue;
            }
            if (($drawn[$field] ?? null) !== (string) $value) {
                $typed[$key] = $value;
            }
        }
        if ($faults !== []) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was saved. Check the fields marked.', $faults), self::FORM, $page);
        }
        if ($typed === []) {
            return $this->outcome->done($request, $page, 'Nothing changed');
        }
        $saved = 0;
        foreach ($typed as $key => $value) {
            $etag = RecordTags::sent($request, $key);
            if ($etag === null) {
                return $this->outcome->untagged($request, 'setSetting', self::FORM, $page);
            }
            $set = $this->api->setSetting($key, new SetSettingRequest($value), $etag);
            if ($set instanceof Refusal) {
                return $saved === 0
                    ? $this->outcome->refused($request, $set, 'setSetting', self::FORM, $page, ['settingKey' => $key])
                    : $this->outcome->partlyDone($request, $this->refusals->forPerson($set, 'setSetting'), self::FORM, $page, $saved + 1 < count($typed) ? SeveralCallSave::SOME_SAVED_STALE : SeveralCallSave::OTHERS_SAVED, false);
            }
            $saved++;
        }

        return $this->outcome->done($request, $page, 'Event settings saved');
    }

    /**
     * The cancellation fee typed, a whole percent from 0 to 100.
     *
     * @param  Request  $request  The form.
     * @return int|string|null The percent; null where it was left empty; the words of a fault where it is not
     *                         a whole percent.
     */
    private static function percent(Request $request): int|string|null
    {
        $percent = trim(FormInput::text($request, TermsForm::FEE));
        if ($percent === '') {
            return null;
        }

        return preg_match('/^[0-9]{1,3}$/', $percent) === 1 && (int) $percent <= 100 ? (int) $percent : 'Enter a whole percent from 0 to 100.';
    }
}
