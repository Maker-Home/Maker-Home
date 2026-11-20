<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\ApiClient\SettingType;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/settings/{settingKey}`: replace a setting's value (setSetting, docs/design.md OPS-16,
 * SEC-4), which asks for a reauthentication each time (SEC-59).
 *
 * The value is sent as the type the setting is declared with, which its page put in the form: a whole
 * number goes as a number, a yes or no as true or false, and a structured value as the JSON typed,
 * objects kept apart from lists, so a list stays a list and `{}` an object. A whole number or a yes or
 * no that does not read as one goes as the text typed, and the API says what is wrong with it; JSON
 * that does not read is not sent. A whole number longer than PHP holds exactly (more than 18 digits) goes as
 * the text typed too, never as the largest number. The value is kept a secret only when the person pressed
 * the button that says so, behind its confirm. What was typed for a secret is never put back into the form.
 *
 * A secret's field is always drawn empty, so a secret's field left empty keeps the value stored: nothing is
 * sent, and the form says to type the new value. Clearing a secret text is its own tick, which sends the
 * empty text; the field is never read as a clearing (docs/design.md SEC-4). The value goes with the setting's
 * version tag the form was drawn with ({@see RecordTags}).
 */
final readonly class SetSetting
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
     * Send the new value.
     *
     * @param  Request  $request  The form: `value`, `type`, and `secret`, `wasSecret` and `clear` when they are 1.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): RedirectResponse
    {
        $type = $request->input('type');
        $type = SettingType::tryFrom(is_string($type) ? $type : '') ?? SettingType::Text;
        $value = $request->input('value');
        $secret = $request->input('secret') === '1';
        $wasSecret = $request->input('wasSecret') === '1';
        $clear = $wasSecret && $request->input('clear') === '1';
        $page = $this->urls->route('admin.settings.show', ['settingKey' => $settingKey]);
        $input = ['type' => $type->value];
        if (! $secret && ! $wasSecret && is_string($value)) {
            $input['value'] = $value;
        }
        $etag = RecordTags::sent($request);
        $input['etag'] = $etag ?? '';
        $outcome = $etag === null ? $this->refusals->untagged('setSetting') : $this->setValue(['settingKey' => $settingKey, 'type' => $type->value, 'value' => is_string($value) ? $value : '', 'secret' => $secret, 'wasSecret' => $wasSecret, 'clear' => $clear], $etag);

        return $this->answers->settle($outcome, $request, 'setSetting', ['settingKey' => $settingKey], $input, $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `settingKey`, `type`, `value` (the text typed), `secret`,
     *                                      `wasSecret` (the setting is a secret now) and `clear` (its
     *                                      clearing was ticked).
     * @param  string  $etag  The setting's version tag the form sent.
     */
    private function setValue(array $data, string $etag): string|ShownRefusal
    {
        $settingKey = is_string($data['settingKey'] ?? null) ? $data['settingKey'] : '';
        $text = is_string($data['value'] ?? null) ? $data['value'] : '';
        $type = SettingType::tryFrom(is_string($data['type'] ?? null) ? $data['type'] : '') ?? SettingType::Text;
        $clear = ($data['clear'] ?? false) === true && $type === SettingType::Text;
        if (($data['wasSecret'] ?? false) === true && $text === '' && ! $clear) {
            return new ShownRefusal(
                RefusalCode::Malformed->value,
                'Nothing was changed. The secret is the same as before. Type a new value to replace it.',
                ['value' => 'Type the new value. If you leave this empty, the current value stays.'],
            );
        }
        $value = $clear ? '' : self::valueOf($type, $text);
        if ($value instanceof ShownRefusal) {
            return $value;
        }
        $set = $this->api->setSetting($settingKey, new SetSettingRequest($value, ($data['secret'] ?? false) === true ? true : Omitted::Field), $etag);
        if ($set instanceof Refusal) {
            return $this->refusals->forPerson($set, 'setSetting');
        }

        return "The setting {$set->key} is saved.";
    }

    /**
     * The value to send for what was typed into the field of a setting of a type. Text is sent with each
     * line ended by a line feed alone, as a field of several lines may send it ended by a return as well.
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
                    'Nothing was saved. The value must be written in JSON.',
                    ['value' => 'Write it in JSON, such as {"name": "value"} or ["one", "two"].'],
                );
            }

            return $tree;
        }

        return match (true) {
            $type === SettingType::Integer && FormInput::wholeNumberOf($text) !== null => (int) $text,
            $type === SettingType::Boolean && in_array($text, ['true', 'false'], true) => $text === 'true',
            $type === SettingType::Text => str_replace("\r\n", "\n", $text),
            default => $text,
        };
    }
}
