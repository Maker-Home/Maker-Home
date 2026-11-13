<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/settings/{settingKey}`: one system setting (readSetting, docs/design.md OPS-16, SEC-4) and
 * the form that changes it. A structured setting is changed in place, part by part (patchSetting); any
 * other is replaced (setSetting), its field shaped by the value it holds now. Both ask for a fresh proof
 * each time, which the API says when the form is sent. A secret's value is never shown: only whether
 * it is set.
 */
final readonly class ShowSetting
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  SystemScreenAnswers  $answers  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(string $settingKey): Response
    {
        $setting = $this->api->readSetting($settingKey);
        $refused = $setting instanceof Refusal ? $this->refusals->forPerson($setting, 'readSetting') : null;

        return new Response($this->views->make('admin.settings.show', [
            'settingKey' => $settingKey,
            'setting' => $setting instanceof Setting ? $setting : null,
            'kind' => $setting instanceof Setting ? self::kindOf($setting) : SetSetting::KIND_TEXT,
            'readRefusal' => $refused,
            'zone' => $this->time->zone(),
            'done' => $this->answers->done(),
            'refusal' => $this->answers->refusal(),
        ])->render(), $refused === null ? 200 : SystemScreenAnswers::status($refused));
    }

    /**
     * What the field for a new value is, from the value the setting holds now: text where that says
     * nothing, as for a secret or a setting not yet set.
     *
     * @param  Setting  $setting  The setting.
     */
    private static function kindOf(Setting $setting): string
    {
        return match (true) {
            is_bool($setting->value) => SetSetting::KIND_BOOLEAN,
            is_int($setting->value) => SetSetting::KIND_INTEGER,
            is_float($setting->value) => SetSetting::KIND_NUMBER,
            default => SetSetting::KIND_TEXT,
        };
    }
}
