<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events\EventSettings;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetSettingRequest;
use App\ApiClient\SettingType;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Events\EventSettingCards;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/eventSettings/cards/{card}`: Save of a card of the Event settings page drawn from the list of
 * its settings ({@see EventSettingCards}; docs/design.md ADM-21, setSetting): the card Waiting list default
 * and each card of the part Every class and event. Each setting is read by the type its read declared, which
 * the card carries: a whole number, a yes-or-no from its switch after a hidden `0`, or one of a text
 * setting's choices. Each is a setting of its own, sent only where it was typed otherwise than the card was
 * drawn with, in the card's order, with that setting's version tag, each asking a reauthentication as every
 * setting does. A number left empty, or one that is not whole, is refused beside it with nothing sent; the
 * range is the server's to say. A refusal with nothing saved comes back above the card in the server's
 * words, with what was typed kept; one after the first was saved says so. Saved, it redraws the card.
 */
final readonly class SaveEventSettingCard
{
    /** What a person is told of a number left empty. */
    public const string NEEDED = 'Enter a number.';

    /** What a person is told of a number that is not whole. */
    public const string NOT_WHOLE = 'Enter a whole number.';

    /** What a person is told of a choice that is not one offered. */
    public const string NOT_OFFERED = 'Choose one of the choices offered.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page.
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
     * Send what changed of the card.
     *
     * @param  Request  $request  The form, with each setting, the values and types it was drawn with and each setting's tag.
     * @param  string  $card  The card's id, one of {@see EventSettingCards::CARDS}, as the route allows.
     */
    public function __invoke(Request $request, string $card): RedirectResponse
    {
        $page = $this->urls->route('admin.eventSettings.index');
        $form = EventSettingCards::form($card);
        if ($this->access->knownNotPermitted('setSetting')) {
            return $this->outcome->notPermitted($request, $form, $page);
        }
        $drawn = FormInput::group($request, EventSettingCards::DRAWN);
        $types = FormInput::group($request, EventSettingCards::TYPE);
        $typed = [];
        $faults = [];
        foreach (array_keys(EventSettingCards::CARDS[$card]['settings']) as $key) {
            $value = self::valueOf($request, $key, SettingType::tryFrom($types[$key] ?? '') ?? SettingType::Integer);
            if ($value instanceof ShownRefusal) {
                $faults[$key] = $value->message;

                continue;
            }
            if (($drawn[$key] ?? null) !== EventSettingCards::drawn($value)) {
                $typed[$key] = $value;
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
                return $saved === 0
                    ? $this->outcome->refused($request, $set, 'setSetting', $form, $page, ['settingKey' => $key])
                    : $this->outcome->partlyDone($request, $this->refusals->forPerson($set, 'setSetting'), $form, $page, $saved + 1 < count($typed) ? SeveralCallSave::SOME_SAVED_STALE : SeveralCallSave::OTHERS_SAVED, false);
            }
            $saved++;
        }

        return $this->outcome->done($request, $page, 'Event settings saved');
    }

    /**
     * One setting as the card sent it, by its declared type.
     *
     * @param  Request  $request  The form.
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
            $choices = EventSettingCards::CHOICES[$key] ?? null;

            return $choices === null || isset($choices[$text]) ? $text : new ShownRefusal(RefusalCode::InvalidArgument->value, self::NOT_OFFERED);
        }
        if ($text === '') {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, self::NEEDED);
        }

        return FormInput::wholeNumberOf($text) ?? new ShownRefusal(RefusalCode::InvalidArgument->value, self::NOT_WHOLE);
    }
}
