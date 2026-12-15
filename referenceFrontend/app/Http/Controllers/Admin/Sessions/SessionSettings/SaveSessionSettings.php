<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions\SessionSettings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\ApiClient\SettingType;
use App\Http\Controllers\Admin\Sessions\SessionTermsDefaults;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Sessions\PricingLevelForm;
use App\Support\Admin\Sessions\SessionSettingCards;
use App\Support\Admin\Sessions\TermsForm;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\TimeBefore;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessionSettings` and `POST /admin/sessionSettings/everySession`: the one Save of a tab of the
 * Session settings page (docs/design.md ADM-21, EVT-7, EVT-44, setSetting). Every setting of the tab's cards
 * ({@see SessionSettingCards}) is read, and each whose value differs from what the tab was drawn with is sent,
 * in the page's order, as a setting of its own with the tag it was drawn with, each asking a reauthentication
 * as every setting does. The card Registration and cancellation is read as the forms' table: when
 * registration closes, until when a person can switch pricing level and until when a cancel gives back
 * everything, each typed as hours or days before the start and sent as whole hours, and the cancellation fee
 * after that deadline, a whole percent. Each is required but the switch of pricing level, which left empty
 * allows no switching, sent as -1 ({@see SessionTermsDefaults::NO_CHANGE}), since a setting holds no null.
 * The tick Refund materials fee is read as the forms send it, `1` kept and `0` refunded, and sent as the
 * setting {@see SessionTermsDefaults::KEEPS_FEE}, true where the fee is kept. A setting kept in seconds is
 * read from its amount and its unit, minutes, hours or days, as seconds ({@see TimeBefore::seconds()}). Every
 * other setting is read by the type its read declared, which the tab carries: a whole number, a yes-or-no
 * from its switch after a hidden `0`, or one of a text setting's choices. A field left empty, or one that is
 * not what its type takes, is refused beside it with nothing sent; the range is the server's to say. A
 * refusal of a setting comes back beside its field in the server's words, with what was typed kept; one
 * because the setting changed since the tab was drawn stands above the tab's cards; one after the first was
 * saved says so. Saved, it lands back on the tab with "Session settings saved".
 */
final readonly class SaveSessionSettings
{
    /** The field of setSetting that a refusal of a setting's value names. */
    private const string VALUE = 'value';

    /** What a person is told of a number left empty. */
    public const string NEEDED = 'Enter a number.';

    /** What a person is told of a number that is not whole. */
    public const string NOT_WHOLE = 'Enter a whole number.';

    /** What a person is told of a choice that is not one offered. */
    public const string NOT_OFFERED = 'Choose one of the choices offered.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The tab's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  RefusalsForPeople  $refusals  A refusal after the first was saved, as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send what changed of the tab.
     *
     * @param  Request  $request  The tab's form, with each field, the values and types it was drawn with and each setting's tag.
     * @param  string  $tab  {@see SessionSettingCards::DEFAULTS} or {@see SessionSettingCards::EVERY_SESSION}, as its route says.
     */
    public function __invoke(Request $request, string $tab): RedirectResponse
    {
        $page = $this->urls->route(SessionSettingCards::ROUTES[$tab]);
        $form = SessionSettingCards::form($tab);
        if ($this->access->knownNotPermitted('setSetting')) {
            return $this->outcome->notPermitted($request, $form, $page);
        }
        $drawn = FormInput::group($request, SessionSettingCards::DRAWN);
        $types = FormInput::group($request, SessionSettingCards::TYPE);
        $typed = [];
        $fields = [];
        $faults = [];
        foreach (SessionSettingCards::of($tab) as $card) {
            $read = $card === SessionSettingCards::TERMS
                ? self::terms($request)
                : self::listed($request, SessionSettingCards::CARDS[$card]['settings'], $types);
            foreach ($read as $field => [$key, $value]) {
                if ($value instanceof ShownRefusal) {
                    $faults[$field] = $value->message;

                    continue;
                }
                if (($drawn[$field] ?? null) !== SessionSettingCards::drawn($value)) {
                    $typed[$key] = $value;
                    $fields[$key] = $field;
                }
            }
        }
        if ($faults !== []) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Nothing was saved. Check the fields marked.', $faults), $form, $page);
        }
        if ($typed === []) {
            return $this->outcome->done($request, $page, 'Nothing changed');
        }
        $saved = 0;
        foreach ($typed as $key => $value) {
            $etag = RecordTags::sent($request, $key);
            if ($etag === null) {
                return $this->outcome->untagged($request, 'setSetting', $form, $page);
            }
            $set = $this->api->setSetting($key, new SetSettingRequest($value), $etag);
            if ($set instanceof Refusal) {
                return $saved === 0 ? $this->refused($request, $set, $form, $page, $key, $fields[$key]) : $this->outcome->partlyDone(
                    $request,
                    self::atField($this->refusals->forPerson($set, 'setSetting'), $fields[$key]),
                    $form,
                    $page,
                    $saved + 1 < count($typed) ? SeveralCallSave::SOME_SAVED_STALE : SeveralCallSave::OTHERS_SAVED,
                    true,
                );
            }
            $saved++;
        }

        return $this->outcome->done($request, $page, 'Session settings saved');
    }

    /**
     * The first setting sent was refused, with nothing saved: back to the tab with the refusal, or on to the
     * dialog that confirms it is you where the server asks it. A refusal of the value stands beside the
     * setting's field too; one because the setting changed since the tab was drawn stands above the cards alone.
     *
     * @param  Request  $request  The tab's form.
     * @param  Refusal  $refusal  The API's refusal.
     * @param  string  $form  The tab's form's name.
     * @param  string  $page  The tab's page.
     * @param  string  $key  The setting refused.
     * @param  string  $field  Its field on the tab.
     */
    private function refused(Request $request, Refusal $refusal, string $form, string $page, string $key, string $field): RedirectResponse
    {
        $response = $this->outcome->refused($request, $refusal, 'setSetting', $form, $page, ['settingKey' => $key]);
        $words = self::valueWords(ShownRefusal::of($refusal));
        if ($words !== null) {
            $this->outcome->alsoAtField($form, $field, $words);
        }

        return $response;
    }

    /**
     * A refusal of one setting after another was saved, drawn beside the setting's field too where it refuses
     * the value.
     *
     * @param  ShownRefusal  $refusal  The refusal as the person reads it.
     * @param  string  $field  The setting's field on the tab.
     */
    private static function atField(ShownRefusal $refusal, string $field): ShownRefusal
    {
        $words = self::valueWords($refusal);

        return $words === null ? $refusal : new ShownRefusal($refusal->code, $refusal->message, [...$refusal->fields, $field => $words], $refusal->permission);
    }

    /**
     * What is said beside a setting's field of a refusal of its value, which names the fields it concerns;
     * null for a refusal that names none, as one because the setting changed since the tab was drawn.
     *
     * @param  ShownRefusal  $refusal  The refusal as the person reads it.
     */
    private static function valueWords(ShownRefusal $refusal): ?string
    {
        if ($refusal->fields === []) {
            return null;
        }
        $words = $refusal->fields[self::VALUE] ?? '';

        return $words !== '' ? $words : $refusal->message;
    }

    /**
     * The card Registration and cancellation as typed, each by its field: its setting and its value, or a
     * refusal whose message is the field's fault.
     *
     * @param  Request  $request  The tab's form.
     * @return array<string, array{0: string, 1: int|bool|ShownRefusal}>
     */
    private static function terms(Request $request): array
    {
        $read = [];
        foreach (SessionTermsDefaults::SETTINGS as $field => $key) {
            $value = $field === TermsForm::FEE ? self::percent($request) : TimeBefore::hours($request, $field);
            $value = is_string($value) && $field !== TermsForm::FEE ? TermsForm::NOT_WHOLE : $value;
            $value = $value === null && $field === TermsForm::CHANGE ? SessionTermsDefaults::NO_CHANGE : $value;
            $read[$field] = [$key, is_int($value) ? $value : new ShownRefusal(RefusalCode::InvalidArgument->value, $value ?? self::NEEDED)];
        }
        $keepsFee = FormInput::text($request, PricingLevelForm::KEEPS_FEE);
        if ($keepsFee === '1' || $keepsFee === '0') {
            $read[PricingLevelForm::KEEPS_FEE] = [SessionTermsDefaults::KEEPS_FEE, $keepsFee === '1'];
        }

        return $read;
    }

    /**
     * The settings of a card drawn from their list as typed, each by its key, which is its field: its value
     * by the type its read declared, or a refusal whose message is the field's fault.
     *
     * @param  Request  $request  The tab's form.
     * @param  array<string, ?string>  $settings  The card's settings, each with its unit.
     * @param  array<string, string>  $types  Each setting's declared type as the tab carried it, by key.
     * @return array<string, array{0: string, 1: int|bool|string|ShownRefusal}>
     */
    private static function listed(Request $request, array $settings, array $types): array
    {
        $read = [];
        foreach ($settings as $key => $unit) {
            $read[$key] = [$key, $unit === SessionSettingCards::SECONDS ? self::seconds($request, $key) : self::valueOf($request, $key, SettingType::tryFrom($types[$key] ?? '') ?? SettingType::Integer)];
        }

        return $read;
    }

    /**
     * One setting as the tab sent it, by its declared type.
     *
     * @param  Request  $request  The tab's form.
     * @param  string  $key  The setting's key, which is its field's name.
     * @param  SettingType  $type  The type its read declared.
     * @return int|bool|string|ShownRefusal The value to send; a refusal whose message is the field's fault.
     */
    private static function valueOf(Request $request, string $key, SettingType $type): int|bool|string|ShownRefusal
    {
        $text = trim(FormInput::text($request, $key));
        if ($type === SettingType::Boolean) {
            return $text === '1';
        }
        if ($type === SettingType::Text) {
            $choices = SessionSettingCards::CHOICES[$key] ?? null;

            return $choices === null || isset($choices[$text]) ? $text : new ShownRefusal(RefusalCode::InvalidArgument->value, self::NOT_OFFERED);
        }
        if ($text === '') {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, self::NEEDED);
        }

        return FormInput::wholeNumberOf($text) ?? new ShownRefusal(RefusalCode::InvalidArgument->value, self::NOT_WHOLE);
    }

    /**
     * A setting kept in seconds as typed, its amount in its unit: the seconds, or a refusal whose message is
     * the field's fault, where it was left empty or is not a whole number of its unit.
     *
     * @param  Request  $request  The tab's form.
     * @param  string  $key  The setting's key, which is its field's name.
     */
    private static function seconds(Request $request, string $key): int|ShownRefusal
    {
        $seconds = TimeBefore::seconds($request, $key);

        return is_int($seconds) ? $seconds : new ShownRefusal(RefusalCode::InvalidArgument->value, $seconds === null ? self::NEEDED : self::NOT_WHOLE);
    }

    /**
     * The cancellation fee typed, a whole percent from 0 to 100.
     *
     * @param  Request  $request  The tab's form.
     * @return int|string|null The percent; null where it was left empty; the words of a fault where it is not
     *                         a whole percent.
     */
    private static function percent(Request $request): int|string|null
    {
        $percent = trim(FormInput::text($request, TermsForm::FEE));
        if ($percent === '') {
            return null;
        }

        return preg_match('/^[0-9]{1,3}$/', $percent) === 1 && (int) $percent <= 100 ? (int) $percent : 'Enter a whole percent from 0 to 100.';
    }
}
