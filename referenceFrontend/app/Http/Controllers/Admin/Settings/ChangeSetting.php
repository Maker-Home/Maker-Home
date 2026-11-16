<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSettingRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/settings/{settingKey}/patch`: change the named parts of a structured setting in place and
 * leave the rest as it is (changeSetting, docs/design.md OPS-16), which asks for a reauthentication each time
 * (SEC-59). The parts are typed as a JSON object, a part set to null removing it; the server checks the
 * result against the setting's own definition. The object is sent as typed, objects kept apart from lists,
 * so a part set to `{}` stays an object and an object keyed by numbers is not made a list. What is not a
 * JSON object with a part in it is not sent.
 */
final readonly class ChangeSetting implements ProvenAction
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
     * Send the change.
     *
     * @param  Request  $request  The form: `patch`, the parts as a JSON object.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): RedirectResponse
    {
        $patch = $request->input('patch');
        $patch = is_string($patch) ? $patch : '';
        $page = $this->urls->route('admin.settings.show', ['settingKey' => $settingKey]);

        return $this->answers->carryOut(
            $this,
            $request,
            'changeSetting',
            ['settingKey' => $settingKey],
            ['settingKey' => $settingKey, 'patch' => $patch],
            ['patch' => $patch],
            $page,
            $page,
        );
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `settingKey` and `patch`, the parts as the JSON typed.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $settingKey = is_string($data['settingKey'] ?? null) ? $data['settingKey'] : '';
        $decoded = json_decode(is_string($data['patch'] ?? null) ? $data['patch'] : '');
        if (! $decoded instanceof \stdClass || get_object_vars($decoded) === []) {
            return new ShownRefusal(
                RefusalCode::Malformed->value,
                'Nothing was changed. Write the entries to change in JSON, inside { }.',
                ['patch' => 'Write at least one entry in JSON, such as {"name": "value"}.'],
            );
        }
        $patched = $this->api->changeSetting($settingKey, new ChangeSettingRequest($decoded));
        if ($patched instanceof Refusal) {
            return $this->refusals->forPerson($patched, 'changeSetting');
        }

        return "The setting {$patched->key} is changed.";
    }
}
