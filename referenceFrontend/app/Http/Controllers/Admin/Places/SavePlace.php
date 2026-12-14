<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\AgeLine;
use App\ApiClient\ApiClient;
use App\ApiClient\CreateAreaRequest;
use App\ApiClient\CreateToolRequest;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Omitted;
use App\ApiClient\PostalAddressInput;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetAreaAgeLinesRequest;
use App\ApiClient\SetAreaAgeLinesRequestAgeLines;
use App\ApiClient\SetAreaHoursRequest;
use App\ApiClient\SetAreaHoursRequestHours;
use App\ApiClient\SetAreaRequirementsRequest;
use App\ApiClient\SetAreaRequirementsRequestCertifications;
use App\ApiClient\SetToolAgeLinesRequest;
use App\ApiClient\SetToolAgeLinesRequestAgeLines;
use App\ApiClient\SetToolRequirementsRequest;
use App\ApiClient\ToolSessionMode;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Certifications\RequirementRows;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\PlaceRequirements;
use App\Services\Admin\Places;
use App\Support\Admin\FormInput;
use App\Support\Admin\HoursInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PlaceWords;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/tools` and `POST /admin/areas`: Create, on a new tool's page or a new area's (docs/design.md
 * ACC-29, D285), which leads to the new one's page; a change is saved by {@see ChangePlace}. A tool's area left at None is sent
 * as none, and so is an area's Inside left at Nothing. An address left empty is sent as none. A tool's
 * Session and Time limit are sent as `sessionMode` and `sessionSeconds`, the minutes typed times sixty, and
 * the server alone says what it takes of them (ACC-9); a time limit that is not a whole number cannot be
 * sent, and goes back to the page marked. A refusal goes back to the new one's page in the API's words, with
 * what was typed and the same idempotency key, so a second press adds nothing more.
 *
 * Once it is made, what its Access group and Requires ask is set as its page's Save sets it ({@see ChangePlace}),
 * each only where it was changed from what the new page drew, and each with the version tag the call before
 * answered: its Age rules, an area's Hours, then the certifications it requires, for an area with its
 * Requirements, the agreements signed and the ID check (setToolRequirements or setAreaRequirements). A band
 * with no line of the three, or hours that cannot be sent, are refused before anything is made. A refusal of
 * any of them leaves the place made: the rest is sent, and the browser goes on to its page, which shows the
 * first refusal above its sections as it shows a refusal of its Save, with what was typed, so it can be saved
 * again there. One that asks the person to confirm it is them draws that dialog, whose answer sends the form
 * again: the create, under the same key, answers the place it made, and the sets are sent again.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class SavePlace
{
    /** The form's name on its page. */
    public const string FORM = 'place';

    /** How many lines an address takes at most, as the contract allows. */
    public const int ADDRESS_LINES = 3;

    /** The field of a tool's form that holds how its sessions run. */
    public const string SESSION_MODE = 'sessionMode';

    /** The field of a tool's form that holds a session's time limit, in minutes. */
    public const string SESSION_MINUTES = 'sessionMinutes';

    /** The operation's field the time limit is sent as, in seconds, which a refusal marks. */
    public const string SESSION_SECONDS = 'sessionSeconds';

    /** The line of pills of a new one's certifications, each sending its id. */
    public const string CERTIFICATIONS = 'certificationIds';

    /** The line of pills of a new area's certifications it marks as required, each sending its id. */
    public const string REQUIRED_CERTIFICATIONS = 'requiredCertificationIds';

    /** The seconds in a minute. */
    private const int MINUTE = 60;

    /**
     * @param  UrlGenerator  $urls  The new one's page, and the page it was made on.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  ApiClient  $api  The API: the tool or the area made, then what its Access and Requires ask.
     */
    public function __construct(
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private ApiClient $api,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: `name`, `areaId`, for a tool its `sessionMode` and `sessionMinutes`, for an area its `address`, and the form's idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $routes = PlaceWords::routes($type);
        $backTo = $this->urls->route($routes.'new');
        $tool = $type === HardwareLocationType::Tool;
        $minutes = $tool ? FormInput::wholeNumberOf(FormInput::text($request, self::SESSION_MINUTES)) : null;
        if ($tool && $minutes === null) {
            return self::notWholeMinutes($request, $this->outcome, $backTo);
        }
        $lines = ChangePlace::ageLinesToSet($request);
        if ($lines instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $lines, self::FORM, $backTo);
        }
        $hours = $tool ? null : HoursInput::changed($request, ChangePlace::DRAWN_HOURS);
        if ($hours instanceof Refusal) {
            return $this->outcome->refused($request, $hours, 'setAreaHours', self::FORM, $backTo);
        }
        $rows = $tool ? null : ChangePlace::requirementsToSet($request);
        $name = FormInput::text($request, 'name');
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        if ($tool) {
            $made = $this->api->createTool(new CreateToolRequest($name, FormInput::filled($request, 'areaId'), self::sessionMode($request, $type), self::seconds($minutes)), $key);
        } else {
            $made = $this->api->createArea(new CreateAreaRequest($name, FormInput::filled($request, 'areaId'), self::address($request)), $key);
        }
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, Places::operation('create', $type), self::FORM, $backTo);
        }
        $page = $this->urls->route($routes.'show', ['placeId' => $made->id]);
        // Its Access group and the certifications it requires, in the order its page's Save sets them, each with
        // the tag the call before answered; a refusal is kept and the rest still sent.
        $etag = $made->etag;
        $first = null;
        if ($lines !== null) {
            $ages = array_keys($lines);
            if ($tool) {
                $set = $this->api->setToolAgeLines($made->id, new SetToolAgeLinesRequest(array_map(static fn (int $fromAge, AgeLine $line): SetToolAgeLinesRequestAgeLines => new SetToolAgeLinesRequestAgeLines($fromAge, $line), $ages, array_values($lines))), $etag);
            } else {
                $set = $this->api->setAreaAgeLines($made->id, new SetAreaAgeLinesRequest(array_map(static fn (int $fromAge, AgeLine $line): SetAreaAgeLinesRequestAgeLines => new SetAreaAgeLinesRequestAgeLines($fromAge, $line), $ages, array_values($lines))), $etag);
            }
            if ($set instanceof Refusal) {
                $first = [ChangePlace::byAge($set, $ages), Places::operation('setAgeLines', $type)];
            } else {
                $etag = $set->etag;
            }
        }
        if ($hours !== null) {
            $body = new SetAreaHoursRequest(array_map(static fn (array $period): SetAreaHoursRequestHours => new SetAreaHoursRequestHours($period['dayOfWeek'], $period['opens'], $period['closes']), $hours['periods']));
            $set = $this->api->setAreaHours($made->id, $body, $etag);
            if ($set instanceof Refusal) {
                $first ??= [HoursInput::byRow($set, $hours['rows']), 'setAreaHours'];
            } else {
                $etag = $set->etag;
            }
        }
        $own = self::certificationsChosen($request, $type);
        if ($own !== [] || $rows !== null) {
            if ($tool) {
                $set = $this->api->setToolRequirements($made->id, new SetToolRequirementsRequest(array_map('strval', array_keys($own))), $etag);
            } else {
                $certifications = array_map(static fn (string $certificationId, bool $required): SetAreaRequirementsRequestCertifications => new SetAreaRequirementsRequestCertifications($certificationId, $required), array_map('strval', array_keys($own)), array_values($own));
                $set = $this->api->setAreaRequirements($made->id, new SetAreaRequirementsRequest($certifications, $rows === null ? Omitted::Field : RequirementRows::inputs($rows)), $etag);
            }
            if ($set instanceof Refusal) {
                $first ??= [$set, PlaceRequirements::operation($type)];
            }
        }
        if ($first !== null) {
            // The place stands: its page shows the refusal with what was typed, the key it was made with left behind.
            // One that asks to confirm it is you draws the dialog, whose answer sends the form again: the create, under
            // its key, answers the place it made, and the sets go through.
            return $this->outcome->refused($request, $first[0], $first[1], self::FORM, $page, PlaceRequirements::pathParameters($type, $made->id), [IdempotencyKeys::FIELD]);
        }

        return $this->outcome->to($page);
    }

    /**
     * The certifications a new one's Requires names, by id: for a tool each it requires; for an area each it
     * marks as required, true, and each other it lists, false.
     *
     * @param  Request  $request  The form.
     * @param  HardwareLocationType  $type  A tool or an area.
     * @return array<string, bool>
     */
    private static function certificationsChosen(Request $request, HardwareLocationType $type): array
    {
        $own = [];
        foreach (FormInput::values($request, self::CERTIFICATIONS) as $certificationId) {
            $own[$certificationId] = false;
        }
        foreach ($type === HardwareLocationType::Area ? FormInput::values($request, self::REQUIRED_CERTIFICATIONS) : [] as $certificationId) {
            $own[$certificationId] = true;
        }

        return $own;
    }

    /**
     * A time limit typed that is not a whole number of minutes: nothing is sent, and the form is drawn again
     * with it marked and what was typed put back.
     *
     * @param  Request  $request  The form.
     * @param  FormOutcome  $outcome  How the write is answered.
     * @param  string  $backTo  The form's page.
     */
    public static function notWholeMinutes(Request $request, FormOutcome $outcome, string $backTo): RedirectResponse
    {
        return $outcome->refusedShown($request, new ShownRefusal(RefusalCode::InvalidArgument->value, 'Enter the time limit as a whole number of minutes.', [self::SESSION_SECONDS => 'Give a whole number of minutes.']), self::FORM, $backTo);
    }

    /**
     * How a tool's sessions run, as chosen; left out for an area, or where nothing the server knows was chosen.
     *
     * @param  Request  $request  The form.
     * @param  HardwareLocationType  $type  A tool or an area.
     */
    public static function sessionMode(Request $request, HardwareLocationType $type): ToolSessionMode|Omitted
    {
        return $type === HardwareLocationType::Tool ? (ToolSessionMode::tryFrom(FormInput::text($request, self::SESSION_MODE)) ?? Omitted::Field) : Omitted::Field;
    }

    /**
     * The seconds in a whole number of minutes.
     *
     * @param  int  $minutes  The minutes.
     */
    public static function seconds(int $minutes): int
    {
        return $minutes * self::MINUTE;
    }

    /**
     * An area's address typed; null where every part of it was left empty.
     *
     * @param  Request  $request  The form.
     */
    public static function address(Request $request): ?PostalAddressInput
    {
        $sent = FormInput::group($request, 'address');
        $text = static fn (mixed $value): string => is_string($value) ? trim($value) : '';
        $typed = is_array($sent['lines'] ?? null) ? $sent['lines'] : [];
        $lines = [];
        for ($line = 0; $line < self::ADDRESS_LINES; $line++) {
            if ($text($typed[$line] ?? null) !== '') {
                $lines[] = $text($typed[$line]);
            }
        }
        $parts = [$text($sent['city'] ?? null), $text($sent['region'] ?? null), $text($sent['postalCode'] ?? null), $text($sent['country'] ?? null)];
        if ($lines === [] && implode('', $parts) === '') {
            return null;
        }

        return new PostalAddressInput($lines, ...$parts);
    }
}
