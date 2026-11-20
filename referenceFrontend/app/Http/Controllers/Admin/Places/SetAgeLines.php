<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\AgeLine;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Support\Admin\PlaceAgeWords;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\PlaceWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /admin/tools/{toolId}/ageLines` and the same for an area: Save, on the form of Edit age rules
 * (docs/design.md AGE-4, PRM-13, setToolAgeLines, setAreaAgeLines). Every band the form drew is sent
 * whole, each by the age it starts at with the line chosen for it.
 *
 * The operations set the lines whole and take no version, so the place is read first (readTool or
 * readArea), and the form carries, for each band, the place's own line as the form was drawn from it.
 * Where the place's own lines as they stand already are the ones chosen, nothing is sent and it is done,
 * so a second press reads as done. Where they are no longer the ones the form was drawn from, someone
 * changed them meanwhile: nothing is sent, and the form is drawn again from the place as it now stands,
 * with a line that says so, so a stale form never undoes another's change. A form sent without the lines
 * it was drawn from, or with a band given no line of the three, is refused on the page and nothing is sent.
 *
 * The API asks for a recent reauthentication, so the first answer may draw the dialog that confirms it
 * is you over the form's page, and its one answer sends the form again. A refusal of one band, which the
 * API names by its place in what was sent, is given to the page by the age the band starts at, so it is
 * drawn beside its band and what was chosen is put back on the band it was chosen for. Back to the
 * place's page.
 */
final readonly class SetAgeLines
{
    /** The form's name on its page. */
    public const string FORM = 'ageLines';

    /** The form's field that carries the bands, each by the age it starts at. */
    public const string FIELD = 'ageLines';

    /** Each band's field of the line chosen. */
    public const string LINE = 'line';

    /** Each band's field of the place's own line as the form was drawn from it. */
    public const string DRAWN = 'drawn';

    /** What the page says where the place's own lines changed since the form was drawn. */
    public const string CHANGED_SINCE = 'Someone changed the age rules here since you opened them. Check them and save again.';

    /** What the page says where the form was sent without the lines it was drawn from. */
    public const string NOT_DRAWN = 'This form is out of date. Open it again and save.';

    /** What the page says where a band was sent with no line it can send. */
    private const string NOT_SENT = 'Some of what was entered needs another look.';

    /** What the page says once the lines are saved, or already stood as chosen. */
    private const string DONE = 'Age rules saved. Scans here are checked against them from now on.';

    /**
     * @param  Places  $places  The tools and areas.
     * @param  UrlGenerator  $urls  The place's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A fault of the form found here.
     */
    public function __construct(
        private Places $places,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `ageLines`, by the age each band starts at, its `line` and its `drawn`.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::requiredId($request);
        $routes = PlaceWords::routes($type);
        $backTo = $this->urls->route($routes.'ageLines.edit', ['placeId' => $placeId]);
        $shown = $this->urls->route($routes.'show', ['placeId' => $placeId]);
        $place = $this->places->read($type, $placeId);
        if ($place instanceof Refusal) {
            return $this->outcome->refused($request, $place, Places::operation('read', $type), self::FORM, $backTo);
        }
        $sent = self::read($request);
        if ($sent instanceof ShownRefusal) {
            $this->feedback->refused($sent, self::FORM);
            if ($sent->code === RefusalCode::Malformed->value) {
                $request->flashExcept(['_token']);
            }

            return new RedirectResponse($backTo, 303);
        }
        [$lines, $drawn] = $sent;
        $own = self::own($place);
        if ($own === array_map(static fn (AgeLine $line): string => $line->value, $lines)) {
            return $this->outcome->done($request, $shown, self::DONE);
        }
        if ($own !== $drawn) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::VersionNotCurrent->value, self::CHANGED_SINCE), self::FORM);

            return new RedirectResponse($backTo, 303);
        }
        $ages = array_keys($lines);
        $set = $this->places->setAgeLines($type, $placeId, array_map(static fn (int $fromAge, AgeLine $line): array => ['fromAge' => $fromAge, 'line' => $line], $ages, array_values($lines)));
        if ($set instanceof Refusal) {
            return $this->outcome->refused($request, self::byAge($set, $ages), Places::operation('setAgeLines', $type), self::FORM, $backTo, PlaceRequirements::pathParameters($type, $placeId));
        }

        return $this->outcome->done($request, $shown, self::DONE);
    }

    /**
     * The place's own lines as they stand, by the age each band starts at.
     *
     * @param  PlaceShown  $place  The place, as read.
     * @return array<int, string>
     */
    private static function own(PlaceShown $place): array
    {
        $own = [];
        foreach ($place->ageLines ?? [] as $band) {
            $own[$band->fromAge] = PlaceAgeWords::value($band->line);
        }
        ksort($own);

        return $own;
    }

    /**
     * The bands as the form sent them, each line chosen and each line the form was drawn from, by the age
     * each band starts at; or a refusal for the page where a band has no line of the three, or the form
     * carries no line it was drawn from.
     *
     * @param  Request  $request  The form.
     * @return array{0: array<int, AgeLine>, 1: array<int, string>}|ShownRefusal
     */
    private static function read(Request $request): array|ShownRefusal
    {
        $sent = $request->input(self::FIELD);
        $lines = [];
        $drawn = [];
        $faults = [];
        foreach (is_array($sent) ? $sent : [] as $fromAge => $given) {
            $given = is_array($given) ? $given : [];
            $was = $given[self::DRAWN] ?? null;
            if (! is_int($fromAge) || $fromAge < 0 || ! is_string($was) || AgeLine::tryFrom($was) === null) {
                return new ShownRefusal(RefusalCode::VersionNotCurrent->value, self::NOT_DRAWN);
            }
            $drawn[$fromAge] = $was;
            $line = AgeLine::tryFrom(is_string($given[self::LINE] ?? null) ? $given[self::LINE] : '');
            if ($line === null) {
                $faults[self::FIELD.'.'.$fromAge.'.'.self::LINE] = 'Choose one of the three.';

                continue;
            }
            $lines[$fromAge] = $line;
        }
        if ($drawn === []) {
            return new ShownRefusal(RefusalCode::VersionNotCurrent->value, self::NOT_DRAWN);
        }
        if ($faults !== []) {
            return new ShownRefusal(RefusalCode::Malformed->value, self::NOT_SENT, $faults);
        }
        ksort($lines);
        ksort($drawn);

        return [$lines, $drawn];
    }

    /**
     * The API's refusal with each band it names by its place in what was sent named instead by the age
     * the band starts at, as the form's fields name it.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  list<int>  $ages  The age each band sent starts at, in the order sent.
     */
    private static function byAge(Refusal $refusal, array $ages): Refusal
    {
        $error = $refusal->error;
        $fields = [];
        foreach ($error->fields as $field => $words) {
            $named = preg_match('/^'.self::FIELD.'\.(\d+)\.(\w+)$/', $field, $at) === 1 && isset($ages[(int) $at[1]])
                ? self::FIELD.'.'.$ages[(int) $at[1]].'.'.$at[2] : $field;
            $fields[$named] = $words;
        }

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, $error->certifications,
            $error->checkIn, $error->heldUp, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, null));
    }
}
