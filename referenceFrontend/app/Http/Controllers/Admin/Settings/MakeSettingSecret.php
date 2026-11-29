<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SetSettingRequest;
use App\ApiClient\SettingType;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/settings/{settingKey}/secret`: Make secret in More on a setting's page ({@see ShowSetting}), which
 * saves the value typed into its confirm as the setting's value and keeps it secret from then on (setSetting
 * with `secret`, docs/design.md OPS-16, SEC-4), asking for a reauthentication each time (SEC-59). It is offered
 * behind a confirm on text that is not secret and not kept by key, and goes with the setting's version tag the
 * confirm was drawn with ({@see RecordTags}). The value is sent as text, each line ended by a line feed alone
 * ({@see ChangeSetting::valueOf()}). What was typed is put back into no form, after a refusal or after the
 * dialog that confirms it is you, whose fields wait encrypted. It leads back to the setting's page, keeping
 * where it was opened from, as the query carries it or, after the dialog, as the confirm's form carries it
 * ({@see OpenedFrom::keptOrSent()}), and a refusal is the page's notice.
 */
final readonly class MakeSettingSecret
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on, through a reauthentication when one is needed.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The setting's page.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * Keep it secret.
     *
     * @param  Request  $request  The confirmed form: `value`, with its forgery token and the setting's version tag.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): RedirectResponse
    {
        $page = $this->urls->route('admin.settings.show', ['settingKey' => $settingKey, ...OpenedFrom::keptOrSent($request)]);
        $value = $request->input('value');
        $etag = RecordTags::sent($request);
        $outcome = $etag === null ? $this->refusals->untagged('setSetting') : $this->makeSecret($settingKey, is_string($value) ? $value : '', $etag);

        return $this->answers->settle($outcome, $request, 'setSetting', ['settingKey' => $settingKey], [], $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  string  $settingKey  The setting's key.
     * @param  string  $text  The value typed.
     * @param  string  $etag  The setting's version tag the form sent.
     */
    private function makeSecret(string $settingKey, string $text, string $etag): string|ShownRefusal
    {
        $value = ChangeSetting::valueOf(SettingType::Text, $text);
        if ($value instanceof ShownRefusal) {
            return $value;
        }
        $set = $this->api->setSetting($settingKey, new SetSettingRequest($value, true), $etag);
        if ($set instanceof Refusal) {
            return $this->refusals->forPerson($set, 'setSetting');
        }

        return "The setting {$settingKey} is saved and kept secret.";
    }
}
