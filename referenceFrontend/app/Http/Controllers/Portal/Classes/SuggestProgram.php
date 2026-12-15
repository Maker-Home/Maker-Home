<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RequestSessionRequest;
use App\ApiClient\RequestSessionRequestSuggestion;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/classes/suggestions`: Submit, on the form of a suggestion ({@see ShowSuggestProgram}), which
 * suggests a class that does not exist yet, by the name and the description typed, the area chosen, where one
 * was, and the days and the times ticked (`requestSession`, docs/design.md EVT-17). It comes back to the page of classes, which says
 * "Suggestion sent" once; a refusal goes back to the form in the server's words, with what was typed kept.
 * The form carries the key its page drew, so a second press suggests once (API-4).
 */
final readonly class SuggestProgram
{
    /** The form's name. */
    public const string FORM = 'suggestClass';

    /** The group of fields of the suggestion, as the operation names it. */
    public const string FIELD = 'suggestion';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is suggesting.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form and the page of classes.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Suggest.
     *
     * @param  Request  $request  The form, with its idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $form = $this->urls->route('portal.classes.suggest');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $form);
        }
        $typed = FormInput::group($request, self::FIELD);
        $text = static fn (string $name): string => is_string($typed[$name] ?? null) ? trim($typed[$name]) : '';
        $sent = $this->api->requestSession($token->person->id, new RequestSessionRequest(
            suggestion: new RequestSessionRequestSuggestion($text('name'), $text('description'), $text('areaId') === '' ? Omitted::Field : $text('areaId')),
            weekdays: SuitingTimes::weekdays($request),
            timesOfDay: SuitingTimes::timesOfDay($request),
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'requestSession', self::FORM, $form);
        }

        return $this->outcome->done($request, $this->urls->route('portal.classes'), 'Suggestion sent');
    }
}
