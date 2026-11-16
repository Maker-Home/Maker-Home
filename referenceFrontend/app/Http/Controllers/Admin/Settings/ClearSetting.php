<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/settings/{settingKey}/unset`: put a setting back to its default (clearSetting,
 * docs/design.md OPS-16, R133), which asks for a reauthentication each time (SEC-59). Its stored value is
 * removed, and the setting then reads its declared default, a secret only where its declaration makes it
 * one. It is offered behind a confirm on a setting that is set.
 */
final readonly class ClearSetting implements ProvenAction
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
     * @param  Request  $request  The confirmed form, which carries nothing but its forgery token.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): RedirectResponse
    {
        $page = $this->urls->route('admin.settings.show', ['settingKey' => $settingKey]);

        return $this->answers->carryOut($this, $request, 'clearSetting', ['settingKey' => $settingKey], ['settingKey' => $settingKey], [], $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `settingKey`.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $settingKey = is_string($data['settingKey'] ?? null) ? $data['settingKey'] : '';
        $unset = $this->api->clearSetting($settingKey);
        if ($unset instanceof Refusal) {
            return $this->refusals->forPerson($unset, 'clearSetting');
        }

        return "The setting {$settingKey} is back to its default.";
    }
}
