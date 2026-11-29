<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/settings/{settingKey}`: Reset to default in More on a setting's page ({@see ShowSetting}), which
 * puts the setting back to its default (clearSetting, docs/design.md OPS-16, R133) and asks for a
 * reauthentication each time (SEC-59). Its stored value is removed, and the setting then reads its declared
 * default, a secret only where its declaration makes it one. It is offered behind a confirm on a setting that is
 * set, and goes with the setting's version tag the confirm was drawn with ({@see RecordTags}). It leads back to
 * the setting's page, keeping where it was opened from, as the query carries it or, after the dialog that
 * confirms it is you, as the confirm's form carries it ({@see OpenedFrom::keptOrSent()}), and a refusal is the
 * page's notice.
 */
final readonly class ClearSetting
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
     * Put it back.
     *
     * @param  Request  $request  The confirmed form, which carries its forgery token and the setting's version tag.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): RedirectResponse
    {
        $page = $this->urls->route('admin.settings.show', ['settingKey' => $settingKey, ...OpenedFrom::keptOrSent($request)]);

        $etag = RecordTags::sent($request);
        $outcome = $etag === null ? $this->refusals->untagged('clearSetting') : $this->unsetValue(['settingKey' => $settingKey], $etag);

        return $this->answers->settle($outcome, $request, 'clearSetting', ['settingKey' => $settingKey], ['etag' => $etag ?? ''], $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `settingKey`.
     * @param  string  $etag  The setting's version tag the form sent.
     */
    private function unsetValue(array $data, string $etag): string|ShownRefusal
    {
        $settingKey = is_string($data['settingKey'] ?? null) ? $data['settingKey'] : '';
        $unset = $this->api->clearSetting($settingKey, $etag);
        if ($unset instanceof Refusal) {
            return $this->refusals->forPerson($unset, 'clearSetting');
        }

        return "The setting {$settingKey} is back to its default.";
    }
}
