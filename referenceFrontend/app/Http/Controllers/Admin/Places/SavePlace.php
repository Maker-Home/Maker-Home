<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Places;

use App\ApiClient\HardwareLocationType;
use App\ApiClient\Omitted;
use App\ApiClient\PostalAddressInput;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\ToolSessionMode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\Places;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\PlaceWords;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/tools` and `POST /admin/areas`: add a tool or an area (docs/design.md ACC-29, D285) from its
 * form, and go back to the list; an edit is saved by {@see ChangePlace}. A tool's area left at None is sent
 * as none, and so is an area's Inside left at Nothing. An address left empty is sent as none. A tool's
 * Session and Time limit are sent as `sessionMode` and `sessionSeconds`, the minutes typed times sixty, and
 * the server alone says what it takes of them (ACC-9); a time limit that is not a whole number cannot be
 * sent, and goes back to the form marked. A refusal goes back to the form in the API's words, with what was
 * typed.
 */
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

    /** The seconds in a minute. */
    private const int MINUTE = 60;

    /**
     * @param  Places  $places  The tools and areas.
     * @param  UrlGenerator  $urls  The list and the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  AdminFeedback  $feedback  A time limit that is not a whole number, shown on the form.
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
            return self::notWholeMinutes($request, $this->feedback, $backTo);
        }
        $saved = $this->places->create($type, FormInput::text($request, 'name'), FormInput::filled($request, 'areaId'), $tool ? null : self::address($request),
            FormInput::text($request, IdempotencyKeys::FIELD), self::sessionMode($request, $type), $minutes === null ? Omitted::Field : self::seconds($minutes));
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, Places::operation('create', $type), self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route($routes.'index'), PlaceWords::noun($type).' added.');
    }

    /**
     * A time limit typed that is not a whole number of minutes: nothing is sent, and the form is drawn again
     * with it marked and what was typed put back.
     *
     * @param  Request  $request  The form.
     * @param  AdminFeedback  $feedback  Where the fault is kept for the form's page.
     * @param  string  $backTo  The form's page.
     */
    public static function notWholeMinutes(Request $request, AdminFeedback $feedback, string $backTo): RedirectResponse
    {
        $feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Enter the time limit as a whole number of minutes.', [self::SESSION_SECONDS => 'Give a whole number of minutes.']), self::FORM);
        $request->flashExcept(['_token']);

        return new RedirectResponse($backTo, 303);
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
