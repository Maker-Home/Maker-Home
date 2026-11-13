<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\SetSettingRequest;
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
 * The value is sent as the kind its field was, so a whole number goes as a number and a yes or no as
 * true or false; what the field holds that is not of its kind goes as the text typed, and the API says
 * what is wrong with it. Marking the value a secret stores it encrypted. What was typed for a secret is
 * never put back into the form.
 */
final readonly class SetSetting implements ProvenAction
{
    /** A field of text. */
    public const string KIND_TEXT = 'text';

    /** A field of a whole number. */
    public const string KIND_INTEGER = 'integer';

    /** A field of any number. */
    public const string KIND_NUMBER = 'number';

    /** A choice of yes or no. */
    public const string KIND_BOOLEAN = 'boolean';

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
     * @param  Request  $request  The form: `value`, `kind`, and `secret` and `wasSecret` when ticked.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): RedirectResponse
    {
        $kind = $request->input('kind');
        $kind = in_array($kind, [self::KIND_TEXT, self::KIND_INTEGER, self::KIND_NUMBER, self::KIND_BOOLEAN], true) ? $kind : self::KIND_TEXT;
        $value = $request->input('value');
        $secret = $request->input('secret') === '1';
        $wasSecret = $request->input('wasSecret') === '1';
        $page = $this->urls->route('admin.settings.show', ['settingKey' => $settingKey]);
        $input = ['kind' => $kind];
        if (! $secret && ! $wasSecret && is_string($value)) {
            $input['value'] = $value;
        }

        return $this->answers->carryOut(
            $this,
            $request,
            'setSetting',
            ['settingKey' => $settingKey],
            ['settingKey' => $settingKey, 'kind' => $kind, 'value' => is_string($value) ? $value : '', 'secret' => $secret],
            $input,
            $page,
            $page,
        );
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `settingKey`, `kind`, `value` (the text typed) and `secret`.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $settingKey = is_string($data['settingKey'] ?? null) ? $data['settingKey'] : '';
        $text = is_string($data['value'] ?? null) ? $data['value'] : '';
        $kind = is_string($data['kind'] ?? null) ? $data['kind'] : self::KIND_TEXT;
        $request = new SetSettingRequest(self::valueOf($kind, $text), ($data['secret'] ?? false) === true ? true : Omitted::Field);
        $set = $this->api->setSetting($settingKey, $request);
        if ($set instanceof Refusal) {
            return $this->refusals->forPerson($set, 'setSetting');
        }

        return "The setting {$set->key} is saved.";
    }

    /**
     * The value to send for what was typed into a field of a kind.
     *
     * @param  string  $kind  The field's kind.
     * @param  string  $text  What was typed.
     */
    private static function valueOf(string $kind, string $text): string|int|float|bool
    {
        return match (true) {
            $kind === self::KIND_INTEGER && preg_match('/^-?\d+$/', $text) === 1 => (int) $text,
            $kind === self::KIND_NUMBER && is_numeric($text) => (float) $text,
            $kind === self::KIND_BOOLEAN && in_array($text, ['true', 'false'], true) => $text === 'true',
            default => $text,
        };
    }
}
