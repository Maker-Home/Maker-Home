<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\AccessArea;
use App\ApiClient\AgeLine;
use App\ApiClient\ApiClient;
use App\ApiClient\AreaRequirement;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RequirementType;
use App\ApiClient\SetAreaHoursRequest;
use App\ApiClient\SetAreaHoursRequestHours;
use App\ApiClient\Tool;
use App\ApiClient\ToolSessionMode;
use App\Http\Controllers\Admin\Certifications\RequirementRows;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\HoursInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\PlaceAgeWords;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\PlaceWords;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Admin\ToolSessionWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/tools/{toolId}` and `PATCH /admin/areas/{areaId}`: the head's Save on a tool's page or an
 * area's, which is its form (docs/design.md ACC-29, ACC-16, ACC-30, AGE-4, PRM-13), sending each group only
 * where what was typed differs from what the form was drawn with (the hidden fields {@see DRAWN_DETAILS},
 * {@see DRAWN_AGE_LINES}, {@see DRAWN_HOURS} and {@see DRAWN_REQUIREMENTS}); a form sent with nothing changed
 * calls nothing. Its calls go in this one order, each with the version tag the call before it answered
 * ({@see SeveralCallSave}):
 *
 * 1. Age rules (setToolAgeLines or setAreaAgeLines): the line chosen for every band the group drew, sent
 *    whole, each by the age its band starts at. It asks a recent reauthentication.
 * 2. Hours, of an area alone (setAreaHours): every row not left blank, sent whole ({@see HoursInput}), none
 *    being every hour. It asks a recent reauthentication.
 * 3. Requirements, of an area alone (setAreaRequirements): the rows whole, in their order
 *    ({@see RequirementRows}), with the area's own certifications as they stand, read just before the calls,
 *    so a save never drops one, and nothing is sent where that read gives none; the first call's tag refuses a
 *    form drawn before someone else changed the
 *    area. It asks a recent reauthentication.
 *    The three go first, so nothing is saved before the dialog that confirms it is you, drawn over the page,
 *    whose one answer sends the form again whole; none is sent, and so no dialog is asked, where its group was
 *    left as drawn.
 * 4. Its own fields (changeTool or changeArea): the name, a tool's area and its Session and Time limit, an
 *    area's Inside, sent only where it changed, and its address. A tool's area left at None is sent as none,
 *    and so is an area's Inside left at Nothing, and an address left empty. A tool's area is not sent for a
 *    person who may not see areas: the page draws it in words.
 *
 * Every group is read only where the person may call changeTool, or changeArea: the page draws every group
 * and Save disabled for anyone who may not, so nothing of them arrives; a form sent anyway by a person known not
 * to be allowed it is answered as the disabled Save would be, and nothing is sent ({@see FormOutcome::notPermitted()}).
 * A group posted without what it was drawn with is not sent, never read as cleared. A time limit that is not
 * a whole number, a band with no line of the three, or a row whose day is none of the seven is refused before
 * anything is sent. A refusal with nothing saved yet comes back to the page in the server's words, with what
 * was typed, the tag it was sent with and the values as drawn ({@see RecordTags::keptFromSending()}), or, for
 * a reauthentication, as its dialog; one after an earlier call saved comes back with the refusal at its field,
 * a band's beside its band, a period's beside its row and a requirement's on its row, and the line that the
 * other changes were saved, with what was typed ({@see SeveralCallSave::refusedAfterSaving()}). A press of
 * "+ Add hours", "+ Add requirement" or a row's Remove sent with script off saves nothing and draws the page
 * again with one row more or one row less in that list ({@see FormOutcome::rowsChanged()}). The answer is the
 * place's page, keeping the list it was opened from.
 */
final readonly class ChangePlace
{
    /** The form's name on its page, the same as a new one's. */
    public const string FORM = SavePlace::FORM;

    /** The form's field that carries the bands of Age rules, each by the age it starts at. */
    public const string AGE_LINES = 'ageLines';

    /** Each band's field of the line chosen. */
    public const string LINE = 'line';

    /** The hidden field of the place's own fields the form was drawn with, as {@see getDetails()} writes them. */
    public const string DRAWN_DETAILS = 'drawnFacts';

    /** The hidden field of the place's own line for each band as the form was drawn, as {@see ageLinesDrawn()} writes them. */
    public const string DRAWN_AGE_LINES = 'drawnAgeLines';

    /** The hidden field of an area's hours as the form was drawn, as {@see HoursInput::drawn()} writes them. */
    public const string DRAWN_HOURS = 'drawnHours';

    /** The hidden field of an area's own requirements as the form was drawn, as {@see requirementsDrawn()} writes them. */
    public const string DRAWN_REQUIREMENTS = 'drawnRequirements';

    /** What the page says where a band was sent with no line it can send. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /** What the page says where the area's certifications could not be read just before its requirements are saved. */
    public const string NOT_READ = 'Nothing was saved: the area\'s certifications could not be read. Try again in a minute.';

    /**
     * @param  ApiClient  $api  The API, for an area's hours.
     * @param  Places  $places  The tools and areas.
     * @param  PlaceRequirements  $requirements  An area's requirements, set with its certifications.
     * @param  UrlGenerator  $urls  The place's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     * @param  CurrentPerson  $access  Whether the person may manage the tool or the area.
     */
    public function __construct(
        private ApiClient $api,
        private Places $places,
        private PlaceRequirements $requirements,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $routes = PlaceWords::routes($type);
        $backTo = $this->urls->route($routes.'show', ['placeId' => $placeId, ...OpenedFrom::keptOrSent($request)]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $tool = $type === HardwareLocationType::Tool;
        // Save is drawn disabled for a person who may not change the place: a form sent anyway is answered so.
        if ($this->access->knownNotPermitted(Places::operation('change', $type))) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $manages = $this->access->mayCall(Places::operation('change', $type));
        $minutes = $manages && $tool ? FormInput::wholeNumberOf(trim(FormInput::text($request, SavePlace::SESSION_MINUTES))) : null;
        if ($manages && $tool && $minutes === null) {
            return SavePlace::notWholeMinutes($request, $this->outcome, $backTo);
        }
        // A tool's area is chosen only by a person who may see areas; for anyone else it is drawn in words and kept.
        $areaSent = ! $tool || $this->access->mayCall('listAreas');
        $lines = $manages ? self::ageLinesToSet($request) : null;
        if ($lines instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $lines, self::FORM, $backTo);
        }
        $hours = $manages && ! $tool ? HoursInput::changed($request, self::DRAWN_HOURS) : null;
        if ($hours instanceof Refusal) {
            return $this->outcome->refused($request, $hours, 'setAreaHours', self::FORM, $backTo);
        }
        $rows = $manages && ! $tool ? self::requirementsToSet($request) : null;
        $details = $manages && self::getDetails($request, $type, $areaSent) !== FormInput::text($request, self::DRAWN_DETAILS);
        if ($lines === null && $hours === null && $rows === null && ! $details) {
            return $this->outcome->done($request, $backTo, 'Nothing changed');
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, Places::operation('change', $type), self::FORM, $backTo);
        }
        // The area's own certifications go with its requirements as they stand, so a save never drops one.
        $area = $rows === null ? null : $this->places->read(HardwareLocationType::Area, $placeId);
        if ($area instanceof Refusal) {
            return $this->outcome->refused($request, $area, 'readArea', self::FORM, $backTo);
        }
        // An area read without its certifications would send them as none and drop every one: nothing is sent.
        if ($area !== null && $area->requirements === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::Unavailable->value, self::NOT_READ), self::FORM, $backTo);
        }
        $save = new SeveralCallSave($etag, ($lines === null ? 0 : 1) + ($hours === null ? 0 : 1) + ($rows === null ? 0 : 1) + ($details ? 1 : 0));
        $for = PlaceRequirements::pathParameters($type, $placeId);
        if ($lines !== null) {
            $ages = array_keys($lines);
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->places->setAgeLines($type, $placeId,
                array_map(static fn (int $fromAge, AgeLine $line): array => ['fromAge' => $fromAge, 'line' => $line], $ages, array_values($lines)), $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, self::byAge($refused, $ages), Places::operation('setAgeLines', $type), $backTo, $for);
            }
        }
        if ($hours !== null) {
            $body = new SetAreaHoursRequest(array_map(
                static fn (array $period): SetAreaHoursRequestHours => new SetAreaHoursRequestHours($period['dayOfWeek'], $period['opens'], $period['closes']), $hours['periods']));
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setAreaHours($placeId, $body, $tag)));
            if ($refused !== null) {
                return $this->refused($request, $save, HoursInput::byRow($refused, $hours['rows']), 'setAreaHours', $backTo, $for);
            }
        }
        if ($rows !== null && $area !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->requirements->setRequirements(HardwareLocationType::Area, $placeId, PlaceRequirements::own($area), $tag, RequirementRows::inputs($rows))));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, 'setAreaRequirements', $backTo, $for);
            }
        }
        if ($details) {
            $areaId = FormInput::filled($request, 'areaId');
            $changedArea = ! $areaSent || (! $tool && $areaId === FormInput::filled($request, 'drawnAreaId')) ? Omitted::Field : $areaId;
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->places->changePlace($type, $placeId, FormInput::text($request, 'name'), $changedArea,
                $tool ? null : SavePlace::address($request), $tag, SavePlace::sessionMode($request, $type), $minutes === null ? Omitted::Field : SavePlace::seconds($minutes))));
            if ($refused !== null) {
                return $this->refused($request, $save, $refused, Places::operation('change', $type), $backTo, null);
            }
        }

        return $this->outcome->done($request, $backTo, $type === HardwareLocationType::Tool ? 'Tool saved' : 'Area saved');
    }

    /**
     * A place's own fields, written the one way that what was typed is compared in: as the form draws them
     * from the place as read, or, given the form's request, as they were typed.
     *
     * @param  PlaceShown|Request  $from  The place as read, or the form.
     * @param  HardwareLocationType  $type  A tool or an area.
     * @param  bool  $areaSent  Whether the form sends the area, as it does where the person may choose it; where
     *                          not, the area is taken as the form was drawn with it.
     */
    public static function getDetails(PlaceShown|Request $from, HardwareLocationType $type, bool $areaSent = true): string
    {
        $tool = $type === HardwareLocationType::Tool;
        if ($from instanceof Request) {
            $address = $tool ? null : SavePlace::address($from);
            $drawn = json_decode(FormInput::text($from, self::DRAWN_DETAILS), true);
            $fields = [
                'name' => FormInput::text($from, 'name'),
                'areaId' => $areaSent ? (FormInput::filled($from, 'areaId') ?? '') : (is_array($drawn) && is_string($drawn['areaId'] ?? null) ? $drawn['areaId'] : ''),
                'address' => $address === null ? null : [...$address->lines, $address->city, $address->region, $address->postalCode, $address->country],
                'sessionMode' => $tool ? FormInput::text($from, SavePlace::SESSION_MODE) : '',
                'sessionMinutes' => $tool ? trim(FormInput::text($from, SavePlace::SESSION_MINUTES)) : '',
            ];
        } else {
            $address = $tool ? null : $from->ownAddress();
            $lines = $address === null ? [] : array_values(array_filter(array_map(trim(...), $address->lines), static fn (string $line): bool => $line !== ''));
            $parts = $address === null ? [] : array_map(trim(...), [$address->city, $address->region, $address->postalCode, $address->country]);
            $mode = $from->sessionMode;
            $fields = [
                'name' => $from->name,
                'areaId' => $from->area === null ? '' : $from->area->id,
                'address' => $lines === [] && implode('', $parts) === '' ? null : [...$lines, ...$parts],
                'sessionMode' => $tool ? ($mode instanceof ToolSessionMode ? $mode->value : ($mode ?? ToolSessionMode::OnAndOff->value)) : '',
                'sessionMinutes' => $tool ? (string) ($from->sessionSeconds === null ? ToolSessionWords::NEW_MINUTES : intdiv($from->sessionSeconds, 60)) : '',
            ];
        }

        return json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * An area's own requirements as read, in order: those an area above lists are that area's and are left
     * out. None for a tool, which lists none of its own.
     *
     * @param  PlaceShown  $place  The place as read.
     * @return list<AreaRequirement>
     */
    public static function ownRequirements(PlaceShown $place): array
    {
        return $place->type === HardwareLocationType::Area
            ? array_values(array_filter($place->areaRequirements ?? [], static fn (AreaRequirement $one): bool => $one->from === null))
            : [];
    }

    /**
     * An area's own requirements, written the one way that the rows typed are compared in: each row as
     * {@see RequirementRows::sent()} gives what is sent, in order.
     *
     * @param  PlaceShown  $place  The area as read.
     */
    public static function requirementsDrawn(PlaceShown $place): string
    {
        $rows = [];
        foreach (self::ownRequirements($place) as $requirement) {
            $type = $requirement->type instanceof RequirementType ? $requirement->type->value : $requirement->type;
            $rows[] = [RequirementRows::TYPE => $type, RequirementRows::DOCUMENT => $type === RequirementType::Agreement->value ? ($requirement->document->id ?? '') : '', RequirementRows::ACCEPTS => ''];
        }

        return json_encode($rows, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The rows of an area's Requirements to send, where the group drew them and what was typed differs from
     * what it was drawn with; null where there is nothing to send. The rows are numbered as they are sent, so
     * a refusal the API names by a row's place is drawn on that row.
     *
     * @param  Request  $request  The form.
     * @return ?list<array{type: string, documentId: string, accepts: string}>
     */
    private static function requirementsToSet(Request $request): ?array
    {
        $drawn = $request->input(self::DRAWN_REQUIREMENTS);
        if (! is_string($drawn)) {
            return null;
        }
        $sent = RequirementRows::sent($request);
        if (json_encode($sent, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE) === $drawn) {
            return null;
        }
        $request->merge([RequirementRows::FIELD => $sent]);

        return $sent;
    }

    /**
     * A place's own line for each band, by the age each band starts at, as the group Age rules carries what
     * it was drawn with: `0:alone 16:withGuardian 18:alone`.
     *
     * @param  PlaceShown  $place  The place as read, with its age lines.
     */
    public static function ageLinesDrawn(PlaceShown $place): string
    {
        $own = [];
        foreach ($place->ageLines ?? [] as $band) {
            $own[$band->fromAge] = PlaceAgeWords::value($band->line);
        }
        ksort($own);

        return self::ageLinesSignature($own);
    }

    /**
     * The line chosen for each band, by the age each band starts at, where the group Age rules was drawn and
     * sent and what was chosen is not what it was drawn with; a refusal for the page where a band it drew has
     * no line of the three, or the form names a band it did not draw.
     *
     * @param  Request  $request  The form.
     * @return array<int, AgeLine>|ShownRefusal|null Null where there is nothing to send.
     */
    private static function ageLinesToSet(Request $request): array|ShownRefusal|null
    {
        $drawn = $request->input(self::DRAWN_AGE_LINES);
        if (! is_string($drawn)) {
            return null;
        }
        $bands = [];
        foreach (array_filter(explode(' ', $drawn), static fn (string $band): bool => $band !== '') as $band) {
            $bands[] = (int) explode(':', $band, 2)[0];
        }
        $sent = $request->input(self::AGE_LINES);
        $sent = is_array($sent) ? $sent : [];
        $lines = [];
        $faults = [];
        foreach (array_unique([...$bands, ...array_keys($sent)]) as $fromAge) {
            $given = is_array($sent[$fromAge] ?? null) ? $sent[$fromAge] : [];
            $line = AgeLine::tryFrom(is_string($given[self::LINE] ?? null) ? $given[self::LINE] : '');
            if ($line === null || ! in_array($fromAge, $bands, true)) {
                $faults[self::AGE_LINES.'.'.$fromAge.'.'.self::LINE] = 'Choose one of the three.';

                continue;
            }
            $lines[(int) $fromAge] = $line;
        }
        if ($faults !== []) {
            return new ShownRefusal(RefusalCode::InvalidArgument->value, self::NOT_SENT, $faults);
        }
        ksort($lines);

        return self::ageLinesSignature(array_map(static fn (AgeLine $line): string => $line->value, $lines)) === $drawn ? null : $lines;
    }

    /**
     * Lines by the age each band starts at, as one text.
     *
     * @param  array<int, string>  $lines  Each band's line, by the age it starts at, in order.
     */
    private static function ageLinesSignature(array $lines): string
    {
        return implode(' ', array_map(static fn (int $fromAge, string $line): string => $fromAge.':'.$line, array_keys($lines), array_values($lines)));
    }

    /**
     * The API's refusal with each band it names by its place in what was sent named instead by the age the
     * band starts at, as the form's fields name it.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  list<int>  $ages  The age each band sent starts at, in the order sent.
     */
    private static function byAge(Refusal $refusal, array $ages): Refusal
    {
        $error = $refusal->error;
        $fields = [];
        foreach ($error->fields as $field => $words) {
            $named = preg_match('/^'.self::AGE_LINES.'\.(\d+)\.(\w+)$/', (string) $field, $at) === 1 && isset($ages[(int) $at[1]])
                ? self::AGE_LINES.'.'.$ages[(int) $at[1]].'.'.$at[2] : (string) $field;
            $fields[$named] = $words;
        }

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, $error->certifications,
            $error->checkIn, $error->linked, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, $error->opensAt));
    }

    /**
     * Where a call is refused: back to the form, with the line that the other changes were saved where an
     * earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise as any refusal, with
     * what was typed, or the dialog that confirms it is you where the call asks one.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal, its fields named as the form names them.
     * @param  string  $operation  The operation refused.
     * @param  string  $backTo  The form's page.
     * @param  ?array<string, string>  $reauthenticationFor  The place, for an operation that asks a reauthentication; null for one that never does.
     */
    private function refused(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $backTo, ?array $reauthenticationFor): RedirectResponse
    {
        return $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), self::FORM, $backTo)
            ?? $this->outcome->refused($request, $refused, $operation, self::FORM, $backTo, $reauthenticationFor);
    }

    /**
     * The version tag an answer carries, or its refusal; empty for one given with none.
     *
     * @param  PlaceShown|AccessArea|Tool|Refusal  $result  The API's answer.
     */
    private static function tagOf(PlaceShown|AccessArea|Tool|Refusal $result): Refusal|string
    {
        return $result instanceof Refusal ? $result : ($result->etag ?? '');
    }
}
