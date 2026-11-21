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
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/tools`, `PATCH /admin/tools/{toolId}` and the same for areas: add a tool or an area, or
 * change one (docs/design.md ACC-29, D285), from its form, and go back to the list. A tool's area left at
 * None is sent as none, and so is an area's Inside left at Nothing. An area's Inside is sent only where it
 * was changed, so a steward who renames their own area is not asked about the area above it. An address
 * left empty is sent as none. A tool's Session and Time limit are sent as `sessionMode` and `sessionSeconds`,
 * the minutes typed times sixty, and the server alone says what it takes of them (ACC-9); a time limit that
 * is not a whole number cannot be sent, and goes back to the form marked. A refusal goes back to the form
 * in the API's words, with what was typed.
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
     * @param  Request  $request  The form: `name`, `areaId`, for a tool its `sessionMode` and `sessionMinutes`, for an area the `drawnAreaId` it was drawn with and the `address`, and a new one's idempotency key or the tag an edit was drawn with.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $type = PlaceType::of($request);
        $placeId = PlaceType::id($request);
        $routes = PlaceWords::routes($type);
        $name = FormInput::text($request, 'name');
        $areaId = FormInput::filled($request, 'areaId');
        $address = $type === HardwareLocationType::Area ? self::address($request) : null;
        $changedArea = $type === HardwareLocationType::Area && $areaId === FormInput::filled($request, 'drawnAreaId') ? Omitted::Field : $areaId;
        $backTo = $placeId === null ? $this->urls->route($routes.'new') : $this->urls->route($routes.'edit', ['placeId' => $placeId]);
        $tool = $type === HardwareLocationType::Tool;
        $mode = $tool ? (ToolSessionMode::tryFrom(FormInput::text($request, self::SESSION_MODE)) ?? Omitted::Field) : Omitted::Field;
        $minutes = $tool ? FormInput::wholeNumberOf(FormInput::text($request, self::SESSION_MINUTES)) : null;
        if ($tool && $minutes === null) {
            $this->feedback->refused(new ShownRefusal(RefusalCode::Malformed->value, 'Enter the time limit as a whole number of minutes.', [self::SESSION_SECONDS => 'Give a whole number of minutes.']), self::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $seconds = $minutes === null ? Omitted::Field : $minutes * self::MINUTE;
        if ($placeId === null) {
            $saved = $this->places->create($type, $name, $areaId, $address, FormInput::text($request, IdempotencyKeys::FIELD), $mode, $seconds);
        } else {
            $etag = RecordTags::sent($request);
            if ($etag === null) {
                return $this->outcome->untagged($request, Places::operation('change', $type), self::FORM, $backTo);
            }
            $saved = $this->places->changePlace($type, $placeId, $name, $changedArea, $address, $etag, $mode, $seconds);
        }
        if ($saved instanceof Refusal) {
            return $this->outcome->refused($request, $saved, Places::operation($placeId === null ? 'create' : 'change', $type), self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route($routes.'index'), $placeId === null ? PlaceWords::noun($type).' added.' : PlaceWords::noun($type).' saved.');
    }

    /**
     * The address typed; null where every part of it was left empty.
     *
     * @param  Request  $request  The form.
     */
    private static function address(Request $request): ?PostalAddressInput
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
