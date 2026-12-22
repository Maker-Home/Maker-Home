<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Settings;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSettingRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\ApiClient\Setting;
use App\ApiClient\SettingType;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Reauthentications;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SettingItems;
use App\Support\Admin\SettingRows;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/settings/{settingKey}`: the Save of a setting's page, which is its form ({@see ShowSetting};
 * docs/design.md OPS-16, SEC-4, SEC-59). The form has two groups, and Save sends each only where something
 * was typed for it, in this one order, each call with the version tag the call before it answered
 * ({@see SeveralCallSave}), each asking for a reauthentication each time:
 *
 * 1. The whole value (setSetting), sent as the type the setting is declared with, which its page put in the
 *    form: a whole number goes as a number, a yes or no as true or false, and a structured value as the JSON
 *    typed, objects kept apart from lists, so a list stays a list and `{}` an object. A whole number or a yes
 *    or no that does not read as one goes as the text typed, and the API says what is wrong with it; JSON that
 *    does not read is not sent. A whole number longer than PHP holds exactly (more than 18 digits) goes as the
 *    text typed too, never as the largest number. A value that is not secret is sent only where it differs
 *    from what the form was drawn with (the hidden field {@see DRAWN_VALUE}). Save never makes a value a
 *    secret: Make secret is a form of its own, behind its confirm ({@see MakeSettingSecret}), so no field or
 *    button of this form sends `secret`. A secret's field is always drawn empty, so a secret's field left
 *    empty keeps the value stored: nothing is sent, and the form says to type the new value. Clearing a
 *    secret text is its own tick, which sends the empty text; the field is never read as a clearing
 *    (docs/design.md SEC-4).
 *    A setting whose value is a list of objects of named text fields ({@see SettingRows}) is sent from its
 *    rows instead, in the order of their positions, a row left empty left out; a press of the rows' Add or
 *    Remove with script off saves nothing and draws the form again with one row more or one row less. A
 *    setting whose value is a list of plain values ({@see SettingItems}), whose type of value the form
 *    carries (`itemType`), is sent from its rows the same way, in the order they stand, a whole number as a
 *    number.
 * 2. The entries to change of a structured setting, in place (changeSetting): a JSON object typed, a part set
 *    to null removing it, sent as typed, objects kept apart from lists, so a part set to `{}` stays an object
 *    and an object keyed by numbers is not made a list. The server checks the result against the setting's own
 *    definition. What is not a JSON object with a part in it is not sent; a field left empty sends nothing.
 *
 * A group drawn disabled posts nothing and is not read. A form sent with nothing changed calls nothing. A
 * refusal with nothing saved yet comes back to the page in the server's words, with what was typed but a
 * secret's value, or, for a reauthentication, as its dialog, whose one answer sends the form again whole; one
 * after the whole value saved comes back with the refusal at its field and the line that the other changes
 * were saved ({@see SeveralCallSave::refusedAfterSaving()}), for a secret with nothing typed put back. What
 * was typed for a secret is never put back into the form, not even by the dialog's Cancel. Each answer leads
 * back to the setting's page, keeping where it was opened from, as the query carries it or, after the dialog,
 * as the form carries it ({@see OpenedFrom::keptOrSent()}), and acts in place, redrawing its head and its
 * form ({@see ShowSetting::DETAILS}).
 */
final readonly class ChangeSetting
{
    /** The form's name on its page. */
    public const string FORM = 'changeSetting';

    /** The hidden field of the value as the form was drawn with it, as its field is filled; never drawn for a secret. */
    public const string DRAWN_VALUE = 'drawnValue';

    /** The hidden field of the type of each value of a setting whose value is a list of plain values. */
    public const string ITEM_TYPE = 'itemType';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  Reauthentications  $reauthentications  The dialog that confirms it is you.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  The setting's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private Reauthentications $reauthentications,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send what changed.
     *
     * @param  Request  $request  The form: `type`, `value`, `drawnValue`, and `wasSecret` and `clear` when they
     *                            are 1, as the whole value's group sends them; `patch`, the entries as
     *                            a JSON object, as the entries' group sends it.
     * @param  string  $settingKey  The setting's key, from the path.
     */
    public function __invoke(Request $request, string $settingKey): RedirectResponse
    {
        $page = $this->urls->route('admin.settings.show', ['settingKey' => $settingKey, ...OpenedFrom::keptOrSent($request)]);
        $rowsChanged = $this->outcome->rowsChanged($request, self::FORM, $page);
        if ($rowsChanged !== null) {
            return $rowsChanged;
        }
        $secret = self::secretTyped($request);
        $typed = self::typed($request, $secret);
        $set = self::valueToSet($request, $settingKey);
        if ($set instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $set, self::FORM, $page, $typed);
        }
        $patch = self::patchToSend($request);
        if ($patch instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $patch, self::FORM, $page, $typed);
        }
        if ($set === null && $patch === null) {
            return $this->outcome->done($request, $page, 'Nothing changed');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->refusedShown($request, $this->refusals->untagged($set !== null ? 'setSetting' : 'changeSetting'), self::FORM, $page, $typed);
        }
        $save = new SeveralCallSave($etag, ($set !== null ? 1 : 0) + ($patch !== null ? 1 : 0));
        $for = ['settingKey' => $settingKey];
        if ($set !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setSetting($settingKey, $set, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'setSetting', $page, $for, $typed, $secret);
            }
        }
        if ($patch !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changeSetting($settingKey, new ChangeSettingRequest($patch), $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'changeSetting', $page, $for, $typed, $secret);
            }
        }

        return $this->outcome->done($request, $page, 'Setting saved');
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
                    RefusalCode::InvalidArgument->value,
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

    /**
     * Whether what was typed into the whole value's field is a secret: the setting is one now.
     *
     * @param  Request  $request  The form.
     */
    private static function secretTyped(Request $request): bool
    {
        return $request->input('wasSecret') === '1';
    }

    /**
     * What is put back into the form after a refusal: the type, the value typed where it is no secret, the
     * entries typed, and the version tag the form was sent with.
     *
     * @param  Request  $request  The form.
     * @param  bool  $secret  Whether the value typed is a secret, which is never put back.
     * @return array<string, mixed>
     */
    private static function typed(Request $request, bool $secret): array
    {
        $typed = [];
        foreach (['type', 'patch'] as $field) {
            $sent = $request->input($field);
            if (is_string($sent)) {
                $typed[$field] = $sent;
            }
        }
        foreach ([SettingRows::FIELD, SettingItems::FIELD] as $group) {
            if (! $secret && FormInput::group($request, $group) !== []) {
                $typed[$group] = FormInput::group($request, $group);
            }
        }
        $value = $request->input('value');
        if (! $secret && is_string($value)) {
            $typed['value'] = $value;
        }
        $typed[RecordTags::FIELD] = RecordTags::sent($request) ?? '';

        return $typed;
    }

    /**
     * The whole value to send: null where the group was not sent, the form drawing it disabled or not at all,
     * and where a value that is no secret is the one the form was drawn with; a refusal the form shows, marking
     * the field, for a secret left empty with no tick to clear it and for a structured value that is not JSON.
     *
     * @param  Request  $request  The form.
     * @param  string  $settingKey  The setting's key, which names a setting drawn as rows ({@see SettingRows}).
     */
    private static function valueToSet(Request $request, string $settingKey): SetSettingRequest|ShownRefusal|null
    {
        $sentType = $request->input('type');
        if (! is_string($sentType)) {
            return null;
        }
        $type = SettingType::tryFrom($sentType) ?? SettingType::Text;
        $shape = SettingRows::of($settingKey);
        if ($type === SettingType::Structured && $shape !== null && $request->input('wasSecret') !== '1') {
            return self::rowsToSet($request, $shape);
        }
        $itemType = $request->input(self::ITEM_TYPE);
        $items = is_string($itemType) ? SettingItems::of(SettingType::tryFrom($itemType)) : null;
        if ($type === SettingType::Structured && $items !== null && $request->input('wasSecret') !== '1') {
            return self::listToSet($request, $items->toValue(FormInput::group($request, SettingItems::FIELD)));
        }
        $value = $request->input('value');
        $text = is_string($value) ? $value : '';
        $wasSecret = $request->input('wasSecret') === '1';
        $clear = $wasSecret && $request->input('clear') === '1' && $type === SettingType::Text;
        if (! $wasSecret) {
            $drawn = $request->input(self::DRAWN_VALUE);
            if (is_string($drawn) && str_replace("\r\n", "\n", $text) === str_replace("\r\n", "\n", $drawn)) {
                return null;
            }
        }
        if ($wasSecret && $text === '' && ! $clear) {
            return new ShownRefusal(
                RefusalCode::InvalidArgument->value,
                'Nothing was changed. The secret is the same as before. Type a new value to replace it.',
                ['value' => 'Type the new value. If you leave this empty, the current value stays.'],
            );
        }
        $sent = $clear ? '' : self::valueOf($type, $text);
        if ($sent instanceof ShownRefusal) {
            return $sent;
        }

        return new SetSettingRequest($sent, Omitted::Field);
    }

    /**
     * The whole value of a setting drawn as rows ({@see SettingRows}): the rows sent, as the list of objects
     * the setting holds, and null where it is the value the form was drawn with.
     *
     * @param  Request  $request  The form.
     * @param  SettingRows  $shape  The setting's rows.
     */
    private static function rowsToSet(Request $request, SettingRows $shape): ?SetSettingRequest
    {
        return self::listToSet($request, $shape->toValue(FormInput::group($request, SettingRows::FIELD)));
    }

    /**
     * The whole value of a list drawn as rows, null where it is the value the form was drawn with.
     *
     * @param  Request  $request  The form.
     * @param  list<\stdClass|string|int>  $value  The list the rows make.
     */
    private static function listToSet(Request $request, array $value): ?SetSettingRequest
    {
        $drawn = $request->input(self::DRAWN_VALUE);
        if (is_string($drawn) && json_encode(json_decode($drawn)) === json_encode($value)) {
            return null;
        }

        return new SetSettingRequest($value, Omitted::Field);
    }

    /**
     * The entries to change: null where the group was not sent, the form drawing it disabled or not at all,
     * and where nothing was typed; a refusal the form shows, marking the field, for what is not a JSON object
     * with a part in it.
     *
     * @param  Request  $request  The form.
     */
    private static function patchToSend(Request $request): \stdClass|ShownRefusal|null
    {
        $patch = $request->input('patch');
        if (! is_string($patch) || trim($patch) === '') {
            return null;
        }
        $decoded = json_decode($patch);
        if (! $decoded instanceof \stdClass || get_object_vars($decoded) === []) {
            return new ShownRefusal(
                RefusalCode::InvalidArgument->value,
                'Nothing was changed. Write the entries to change in JSON, inside { }.',
                ['patch' => 'Write at least one entry in JSON, such as {"name": "value"}.'],
            );
        }

        return $decoded;
    }

    /**
     * Where a call is refused: back to the page with the line that the other changes were saved where an
     * earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), where a secret was typed with nothing
     * typed put back, so the form is drawn from the setting as it now stands, with its new tag; and otherwise through the dialog that confirms it is you where the call asks one, or back to the page with
     * the refusal and what was typed but a secret's value. Where a secret was typed, the dialog's Cancel puts
     * nothing back.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $page  The setting's page.
     * @param  array<string, string>  $for  The setting, for the dialog that confirms it is you.
     * @param  array<string, mixed>  $typed  What is put back into the form.
     * @param  bool  $secret  Whether a secret was typed.
     */
    private function refused(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $page, array $for, array $typed, bool $secret): RedirectResponse
    {
        $shown = $this->refusals->forPerson($refused, $operation);
        $after = match (true) {
            ! $secret => $save->refusedAfterSaving($request, $this->outcome, $shown, self::FORM, $page),
            $save->saved() => $this->outcome->partlyDone($request, $shown, self::FORM, $page, SeveralCallSave::OTHERS_SAVED, false),
            default => null,
        };
        if ($after !== null) {
            return $after;
        }
        $trip = $this->reauthentications->roundTrip($shown, $operation, $for, $request, $secret ? null : self::FORM, $secret ? null : $page);
        if ($trip instanceof RedirectResponse) {
            return $trip;
        }

        return $this->outcome->refusedShown($request, $trip, self::FORM, $page, $typed);
    }

    /**
     * The version tag an answer carries, or its refusal.
     *
     * @param  Setting|Refusal  $result  The API's answer.
     */
    private static function tagOf(Setting|Refusal $result): Refusal|string
    {
        return $result instanceof Refusal ? $result : $result->etag;
    }
}
