<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\Setting;
use App\ApiClient\SettingType;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/settings/{settingKey}`: one system setting (readSetting, docs/design.md OPS-16, SEC-4) and
 * the forms that change it, each shaped by the type the setting is declared with and never by the value
 * it holds now, so a secret whole number is still sent as a number. A structured setting is replaced
 * whole as JSON (setSetting), which is how a list is changed, and an object is also changed in place,
 * part by part (changeSetting). A setting that is set can be put back to its default (clearSetting,
 * R133), behind a confirm. Each asks for a reauthentication each time, which the API says when the form is
 * sent. A secret's value is never shown: only whether it is set. The setting's declared default is shown
 * beside its value and again in the confirm that puts it back (R133), and the page leads to the setting's
 * entries in the audit trail, found by its key (AUD-7). A person who may read settings and not change them
 * is drawn every control disabled, with the kit's sentence (docs/codingStandards.md, Pages).
 *
 * Each form acts in place (public/assets/parts.js): saving the value, saving entries, saving it as a
 * secret and Reset to default each redraw the head, with Reset where the setting is changed, the card
 * that changes it, with its refusal beside its form, and its details ({@see self::PARTS}).
 */
final readonly class ShowSetting
{
    /** The parts a change of the setting redraws: the head, the card with its value and its forms, and its details. */
    public const string PARTS = 'settingHead settingChange settingDetails';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private CurrentPerson $access,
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
            'type' => $setting instanceof Setting ? self::typeOf($setting) : SettingType::Text,
            'current' => $setting instanceof Setting ? self::currentText($setting) : '',
            'readRefusal' => $refused,
            'zone' => $this->time->zone(),
            'done' => $this->feedback->notice(),
            'refusal' => $this->feedback->refusal(),
            'maySet' => $this->access->mayCall('setSetting'),
            'mayChange' => $this->access->mayCall('changeSetting'),
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }

    /**
     * The type the setting's field takes: the one it is declared with, or text for a type this client
     * does not know, which a newer server may send.
     *
     * @param  Setting  $setting  The setting.
     */
    private static function typeOf(Setting $setting): SettingType
    {
        return $setting->type instanceof SettingType ? $setting->type : SettingType::Text;
    }

    /**
     * The value the field starts with: nothing for a secret, the JSON of a structured value, and the
     * value as text for any other.
     *
     * @param  Setting  $setting  The setting.
     */
    private static function currentText(Setting $setting): string
    {
        $value = $setting->value;

        return match (true) {
            $setting->secret, $value === null => '',
            is_bool($value) => $value ? 'true' : 'false',
            is_array($value), $value instanceof \stdClass => (string) json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
            default => (string) $value,
        };
    }
}
