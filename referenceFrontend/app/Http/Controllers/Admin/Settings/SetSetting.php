<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\ApiClient\SettingType;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/settings/{settingKey}`: replace a setting's value (setSetting, docs/design.md OPS-16,
 * SEC-4), which asks for a fresh proof each time (SEC-59).
 *
 * The value is sent as the type the setting is declared with, which its page put in the form: a whole
 * number goes as a number, a yes or no as true or false, and a structured value as the JSON typed,
 * objects kept apart from lists, so a list stays a list and `{}` an object. A whole number or a yes or
 * no that does not read as one goes as the text typed, and the API says what is wrong with it; JSON
 * that does not read is not sent. The value is kept a secret only when the person pressed the button
 * that says so, behind its confirm. What was typed for a secret is never put back into the form.
 */
final readonly class SetSetting implements ProvenAction
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on, through a fresh proof when one is needed.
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
     * Send the new value.
     *
     * @param  Request  $request  The form: `value`, `type`, and `secret` and `wasSecret` when they are 1.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): RedirectResponse
    {
        $type = $request->input('type');
        $type = SettingType::tryFrom(is_string($type) ? $type : '') ?? SettingType::Text;
        $value = $request->input('value');
        $secret = $request->input('secret') === '1';
        $wasSecret = $request->input('wasSecret') === '1';
        $page = $this->urls->route('admin.settings.show', ['settingKey' => $settingKey]);
        $input = ['type' => $type->value];
        if (! $secret && ! $wasSecret && is_string($value)) {
            $input['value'] = $value;
        }

        return $this->answers->carryOut(
            $this,
            $request,
            'setSetting',
            ['settingKey' => $settingKey],
            ['settingKey' => $settingKey, 'type' => $type->value, 'value' => is_string($value) ? $value : '', 'secret' => $secret],
            $input,
            $page,
            $page,
        );
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `settingKey`, `type`, `value` (the text typed) and `secret`.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $settingKey = is_string($data['settingKey'] ?? null) ? $data['settingKey'] : '';
        $text = is_string($data['value'] ?? null) ? $data['value'] : '';
        $type = SettingType::tryFrom(is_string($data['type'] ?? null) ? $data['type'] : '') ?? SettingType::Text;
        $value = self::valueOf($type, $text);
        if ($value instanceof ShownRefusal) {
            return $value;
        }
        $set = $this->api->setSetting($settingKey, new SetSettingRequest($value, ($data['secret'] ?? false) === true ? true : Omitted::Field));
        if ($set instanceof Refusal) {
            return $this->refusals->forPerson($set, 'setSetting');
        }

        return "The setting {$set->key} is saved.";
    }

    /**
     * The value to send for what was typed into the field of a setting of a type.
     *
     * @param  SettingType  $type  The type the setting is declared with.
     * @param  string  $text  What was typed.
     * @return string|int|bool|list<mixed>|\stdClass|ShownRefusal A refusal, marking the field, for a
     *                                                            structured value that is not JSON.
     */
    public static function valueOf(SettingType $type, string $text): string|int|bool|array|\stdClass|ShownRefusal
    {
        if ($type === SettingType::Structured) {
            try {
                $tree = json_decode($text, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                $tree = null;
            }
            if (! $tree instanceof \stdClass && ! (is_array($tree) && array_is_list($tree))) {
                return new ShownRefusal(
                    RefusalCode::Malformed->value,
                    'Nothing was saved: write the whole value as JSON.',
                    ['value' => 'Write a JSON object, such as {"name": "value"}, or a JSON list, such as ["one", "two"].'],
                );
            }

            return $tree;
        }

        return match (true) {
            $type === SettingType::Integer && preg_match('/^-?\d+$/', $text) === 1 => (int) $text,
            $type === SettingType::Boolean && in_array($text, ['true', 'false'], true) => $text === 'true',
            default => $text,
        };
    }
}
