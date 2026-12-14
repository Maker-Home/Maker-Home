<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Hardware;

use App\ApiClient\AccessCredentialType;
use App\ApiClient\ApiClient;
use App\ApiClient\ChangeHardwareRequest;
use App\ApiClient\Hardware;
use App\ApiClient\HardwareType;
use App\ApiClient\Refusal;
use App\ApiClient\SetHardwareCredentialTypesRequest;
use App\ApiClient\SetHardwareLocationRequest;
use App\ApiClient\SetHardwareScreenRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\HardwareSettingFields;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\LocationChoice;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/hardware/{hardwareId}`: the Save of a piece of hardware's page, which is its form
 * ({@see ShowHardware}; docs/design.md HW-5, ACC-24, R519, INT-14), sending each group only where what was typed differs from what the form was drawn with
 * (the hidden fields {@see DRAWN_NAME}, {@see DRAWN_LOCATION}, {@see DRAWN_READS}, {@see DRAWN_SCREEN}, always
 * the piece's as it stood); a form sent with nothing changed calls nothing. Its calls go in this one order,
 * each with the version tag the call before it answered ({@see SeveralCallSave}):
 *
 * 1. Location (setHardwareLocation, or clearHardwareLocation for None). It asks a recent reauthentication.
 * 2. Reads (setHardwareCredentialTypes), the types ticked sent whole. It asks a recent reauthentication.
 *    A piece that reads a type this client does not know draws Reads disabled and never sends it, since the
 *    types are sent whole and that one could not be sent with them ({@see unknownReads()}).
 *    Both go first, so nothing is saved before the dialog that confirms it is you, drawn over the form,
 *    whose one answer sends the form again whole; neither is sent, and so no dialog is asked, where its
 *    group was left as drawn.
 * 3. Name (changeHardware).
 * 4. Screen (setHardwareScreen): the layout and the lines typed, each line whose name or words were typed,
 *    in their order; a layout left empty with no lines clears it, and the hardware shows its default
 *    screen. The form of a type that states its layouts sends the layout chosen and no lines, or, where Web
 *    page is chosen ({@see WEB_PAGE}), an empty layout and the address typed in Address (HW-9, HW-14).
 * 5. Settings (setHardwareSettings), for a type that states them (HW-17): every setting sent whole, a field
 *    left empty as null ({@see HardwareSettingFields}). It asks no reauthentication. A moment typed that is
 *    not one comes back before anything is sent.
 *
 * Each group is read only where the person may make its call, and Location also only where they may list
 * tools and areas, which its choices are read with: the form draws a group disabled for anyone without them, so
 * nothing of it arrives. A change of a group posted anyway by a person known not to be allowed it is answered as
 * its disabled controls would be, and nothing is sent ({@see FormOutcome::notPermitted()}). A refusal with nothing saved yet comes
 * back to the form in the server's words, with what was typed, or, for a reauthentication, as its dialog;
 * one after an earlier call saved comes back with the refusal at its field and the line that the other
 * changes were saved, with what was typed ({@see SeveralCallSave::refusedAfterSaving()}). Each answer leads
 * back to the piece's page, keeping where it was opened from, and acts in place, redrawing its head and its
 * form.
 *
 * The rest of a piece's presses stay out of the form, in the page's More, each for its reason: its key, Set
 * up, Replace key and Revoke key, is another record, and its value is shown once; Update is an order the
 * piece carries out later; Delete is an act that ends the piece.
 */
final readonly class ChangeHardware
{
    /** The form's name on the piece's page. */
    public const string FORM = 'changeHardware';

    /** The field of the ticks of Reads, one value for each type ticked; a new piece's page sends it too. */
    public const string READS = 'credentialTypes';

    /** The most lines a screen shows. */
    public const int MOST_LINES = 8;

    /** The hidden field of the name the form was drawn with. */
    public const string DRAWN_NAME = 'drawnName';

    /** The hidden field of the location the form was drawn with, as {@see LocationChoice} writes it, or empty for none. */
    public const string DRAWN_LOCATION = 'drawnLocation';

    /** The hidden field of the types the piece read as the form was drawn, their values with a space between. */
    public const string DRAWN_READS = 'drawnCredentialTypes';

    /** The hidden field of the screen the form was drawn with, as {@see screenDrawn()} writes it. */
    public const string DRAWN_SCREEN = 'drawnScreen';

    /** The value of Screen's choice Web page, which no layout's name can be, since a name has no dash. */
    public const string WEB_PAGE = 'web-page';

    /** The field of a web page's address. */
    public const string URL = 'url';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The piece's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     * @param  CurrentPerson  $access  Whether the person may manage hardware, and see the places it goes to.
     * @param  OrganizationTime  $moments  The time zone a moment of the settings is typed in.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private CurrentPerson $access,
        private OrganizationTime $moments,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $hardwareId  The piece's id, from the path.
     */
    public function __invoke(Request $request, string $hardwareId): RedirectResponse
    {
        $form = $this->urls->route('admin.hardware.show', ['hardwareId' => $hardwareId, ...OpenedFrom::keptOrSent($request)]);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeHardware', self::FORM, $form);
        }
        if ($this->postedWithoutPermission($request)) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        $location = $this->access->mayCall('setHardwareLocation') && self::mayPlace($this->access) ? self::locationToSet($request) : null;
        $reads = $this->access->mayCall('setHardwareCredentialTypes') ? self::readsToSet($request) : null;
        $name = $this->access->mayCall('changeHardware') ? self::nameToSet($request) : null;
        $screen = $this->access->mayCall('setHardwareScreen') ? self::screenToSet($request) : null;
        $settings = $this->access->mayCall('setHardwareSettings') ? HardwareSettingFields::toSet($request, $this->moments) : null;
        if ($settings instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $settings, self::FORM, $form, notKept: self::secretFields($request));
        }
        $save = new SeveralCallSave($etag, count(array_filter([$location, $reads, $name, $screen, $settings], static fn (mixed $group): bool => $group !== null)));
        $for = ['hardwareId' => $hardwareId];
        if ($location !== null) {
            $operation = $location === false ? 'clearHardwareLocation' : 'setHardwareLocation';
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($location === false ? $this->api->clearHardwareLocation($hardwareId, $tag) : $this->api->setHardwareLocation($hardwareId, $location, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, $operation, $form, $for);
            }
        }
        if ($reads !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setHardwareCredentialTypes($hardwareId, $reads, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'setHardwareCredentialTypes', $form, $for);
            }
        }
        if ($name !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changeHardware($hardwareId, $name, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'changeHardware', $form, null);
            }
        }
        if ($screen !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setHardwareScreen($hardwareId, $screen, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'setHardwareScreen', $form, null);
            }
        }
        if ($settings !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setHardwareSettings($hardwareId, $settings, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'setHardwareSettings', $form, null);
            }
        }
        $shownName = $name !== null && is_string($name->name) ? $name->name : FormInput::text($request, self::DRAWN_NAME);

        return $this->outcome->done($request, $form, $save->saved() ? 'Hardware saved' : 'Nothing changed');
    }

    /**
     * Whether the form sends a change of a group the person is known not to be allowed to make
     * ({@see CurrentPerson::knownNotPermitted()}), by its call's permission, and Location also by the lists its
     * choices are read with. Each such group is drawn disabled, so a browser sends none of it; one that arrives
     * anyway, sent by hand or from a page drawn before the person's role changed, is answered as its disabled
     * control would be, before anything is sent, so no part of what was typed is left out without a word.
     * A group is judged only where its fields arrived, since a group drawn disabled posts nothing.
     *
     * @param  Request  $request  The form's request.
     */
    private function postedWithoutPermission(Request $request): bool
    {
        $known = fn (string ...$operations): bool => array_any($operations, fn (string $operation): bool => $this->access->knownNotPermitted($operation));

        return ($known('setHardwareLocation', 'listTools', 'listAreas') && self::locationToSet($request) !== null)
            || ($known('setHardwareCredentialTypes') && $request->request->has(self::READS) && self::readsToSet($request) !== null)
            || ($known('changeHardware') && $request->request->has('name') && self::nameToSet($request) !== null)
            || ($known('setHardwareScreen') && $request->request->has('layout') && self::screenToSet($request) !== null)
            || ($known('setHardwareSettings') && HardwareSettingFields::toSet($request, $this->moments) !== null);
    }

    /**
     * Whether the person may choose where a piece goes: the tools and the areas it is chosen among are read
     * with their own permissions.
     *
     * @param  CurrentPerson  $access  The person signed in.
     */
    public static function mayPlace(CurrentPerson $access): bool
    {
        return $access->mayCall('listTools') && $access->mayCall('listAreas');
    }

    /**
     * The types ticked, each once, in the order of the client's list; a value that is no type is left out.
     *
     * @param  Request  $request  The form.
     * @return list<AccessCredentialType>
     */
    public static function ticked(Request $request): array
    {
        $values = FormInput::values($request, self::READS);

        return array_values(array_filter(AccessCredentialType::cases(), static fn (AccessCredentialType $type): bool => in_array($type->value, $values, true)));
    }

    /**
     * The screen as the form carries what it was drawn with: its layout, its lines in their order and its web
     * page, written the one way that what was typed is compared in.
     *
     * @param  string  $layout  The layout's name, or empty.
     * @param  array<string, string>  $values  The lines, each by its name.
     * @param  ?string  $url  The web page's address; null for none.
     */
    public static function screenDrawn(string $layout, array $values, ?string $url): string
    {
        return json_encode(['layout' => $layout, 'values' => $values, 'url' => $url], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The types a piece reads that this client does not know, as their values: a server whose list is ahead
     * of the client's. Reads is then drawn disabled and never sent, so a save keeps them.
     *
     * @param  list<string>  $values  The values of the types it reads ({@see readValues()}).
     * @return list<string>
     */
    public static function unknownReads(array $values): array
    {
        return array_values(array_filter($values, static fn (string $value): bool => AccessCredentialType::tryFrom($value) === null));
    }

    /**
     * The values of the types a piece reads, whatever the client made of each.
     *
     * @param  Hardware  $hardware  The piece.
     * @return list<string>
     */
    public static function readValues(Hardware $hardware): array
    {
        return array_map(static fn (AccessCredentialType|string $type): string => $type instanceof AccessCredentialType ? $type->value : $type, $hardware->credentialTypes);
    }

    /**
     * Where the piece goes: false for nowhere; null where the choice is the one the form was drawn with.
     *
     * @param  Request  $request  The form.
     */
    private static function locationToSet(Request $request): SetHardwareLocationRequest|false|null
    {
        // A group drawn disabled posts nothing: a missing field is never read as Nowhere.
        if (! $request->has('location')) {
            return null;
        }
        $sent = FormInput::text($request, 'location');
        if ($sent === FormInput::text($request, self::DRAWN_LOCATION)) {
            return null;
        }
        $choice = LocationChoice::parse($sent);

        return $choice === null ? false : new SetHardwareLocationRequest($choice->type, $choice->id);
    }

    /**
     * What the piece reads: the types ticked, sent whole; null where they are the ones it read as the form was
     * drawn, in whatever order, and where it read a type this client does not know, which could not be sent.
     *
     * @param  Request  $request  The form.
     */
    private static function readsToSet(Request $request): ?SetHardwareCredentialTypesRequest
    {
        $ticked = self::ticked($request);
        $values = array_map(static fn (AccessCredentialType $type): string => $type->value, $ticked);
        sort($values);
        $drawn = array_values(array_filter(explode(' ', FormInput::text($request, self::DRAWN_READS)), static fn (string $value): bool => $value !== ''));
        sort($drawn);
        if (self::unknownReads($drawn) !== []) {
            return null;
        }

        return $values === $drawn ? null : new SetHardwareCredentialTypesRequest($ticked);
    }

    /**
     * The piece's new name, as typed; null where it is the one the form was drawn with.
     *
     * @param  Request  $request  The form.
     */
    private static function nameToSet(Request $request): ?ChangeHardwareRequest
    {
        $typed = trim(FormInput::text($request, 'name'));

        return $typed === FormInput::text($request, self::DRAWN_NAME) ? null : new ChangeHardwareRequest($typed);
    }

    /**
     * What the piece shows: the layout and each line whose name or words were typed, in their order, or, where
     * Web page is chosen, the address typed and no layout; null where it is what the form was drawn with.
     *
     * @param  Request  $request  The form: `layout`, `url`, and `lineName0` to `lineName7` with `lineText0` to `lineText7`.
     */
    public static function screenToSet(Request $request): ?SetHardwareScreenRequest
    {
        $values = [];
        for ($line = 0; $line < self::MOST_LINES; $line++) {
            $name = trim(FormInput::text($request, 'lineName'.$line));
            $text = FormInput::text($request, 'lineText'.$line);
            if ($name !== '' || $text !== '') {
                $values[$name] = $text;
            }
        }
        $layout = trim(FormInput::text($request, 'layout'));
        $url = $layout === self::WEB_PAGE ? trim(FormInput::text($request, self::URL)) : null;
        $layout = $url === null ? $layout : '';
        if (self::screenDrawn($layout, $values, $url) === FormInput::text($request, self::DRAWN_SCREEN)) {
            return null;
        }

        return $url === null ? new SetHardwareScreenRequest($layout, $values) : new SetHardwareScreenRequest($layout, $values, $url);
    }

    /**
     * Where a call is refused: back to the form, with the line that the other changes were saved where an
     * earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise as any refusal, with
     * what was typed, or the dialog that confirms it is you where the call asks one.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $form  The form's page.
     * @param  ?array<string, string>  $reauthenticationFor  The piece, for an operation that asks a reauthentication; null for one that never does.
     */
    private function refused(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $form, ?array $reauthenticationFor): RedirectResponse
    {
        return $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), self::FORM, $form, self::secretFields($request))
            ?? $this->outcome->refused($request, $refused, $operation, self::FORM, $form, $reauthenticationFor, self::secretFields($request));
    }

    /**
     * The fields of the secret settings of the type the form was drawn for, which a refused save never puts
     * back (HW-17).
     *
     * @param  Request  $request  The form.
     * @return list<string>
     */
    private static function secretFields(Request $request): array
    {
        $type = HardwareType::tryFrom(FormInput::text($request, HardwareSettingFields::DRAWN_TYPE));

        return $type === null ? [] : HardwareSettingFields::secretFields($type);
    }

    /**
     * The version tag an answer carries, or its refusal.
     *
     * @param  Hardware|Refusal  $result  The API's answer.
     */
    private static function tagOf(Hardware|Refusal $result): Refusal|string
    {
        return $result instanceof Refusal ? $result : $result->etag;
    }
}
