<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RequestClassRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/classes/{courseId}/requests`: Submit, on a course's page ({@see ShowCourse}), which asks
 * for a class of the course with the days and the times ticked (`requestClass`, docs/design.md EVT-17).
 * It comes back to the course's page, which says "Interest saved" once; a refusal is drawn on the form in
 * the server's words, with the boxes kept. The form carries the key its page drew, so a second press
 * asks once (API-4).
 */
final readonly class RequestCourseClass
{
    /** The form's name on the course's page. */
    public const string FORM = 'requestClass';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is asking.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The course's page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Ask.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $courseId  The course, from the path.
     */
    public function __invoke(Request $request, string $courseId): RedirectResponse
    {
        $page = $this->urls->route('portal.classes.course', ['courseId' => $courseId]);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $page);
        }
        $asked = $this->api->requestClass($token->person->id, new RequestClassRequest(
            courseId: $courseId,
            weekdays: SuitingTimes::weekdays($request),
            timesOfDay: SuitingTimes::timesOfDay($request),
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'requestClass', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Interest saved');
    }
}
