<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeCourseInstructorRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/teaching/courses/{courseId}/instructor`: Mark active or Mark not active, on a row of
 * "Courses you teach" (`changeCourseInstructor` for the signed-in person, docs/design.md CERT-11). One
 * press: it asks no reason and tells nobody. The form's `active` is `1` or `0`, and anything else is
 * refused with no call, as the admin's course page does. Classes comes back and says "Marked active" or
 * "Marked not active" once; a refusal, the second factor not live among them, is shown at its top in the
 * server's words, once the dialog that confirms it is you has been offered where it applies. It sends the
 * version tag the form carries ({@see RecordTags}), empty, since the person is given no row of the course's
 * list of instructors and the server asks none of them.
 */
final readonly class ChangeActive
{
    /** The press's name, as its refusal names it. */
    public const string FORM = 'changeActive';

    /** The form's field that says active or not. */
    public const string ACTIVE = 'active';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is signed in, the instructor marked.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The page of classes.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The row's form, with `active`.
     * @param  string  $courseId  The course, from the path.
     */
    public function __invoke(Request $request, string $courseId): RedirectResponse
    {
        $teaching = $this->urls->route('portal.classes');
        $active = match (FormInput::sent($request, self::ACTIVE)) {
            '1' => true,
            '0' => false,
            default => null,
        };
        if ($active === null) {
            $refusal = new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Choose whether you are active.', 'The frontend did not send the form: active is not 1 or 0.', [self::ACTIVE => 'Choose one.'], null, null, null, null, null, null, null, null, null, null, null, null));

            return $this->outcome->refused($request, $refusal, 'changeCourseInstructor', self::FORM, $teaching);
        }
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $teaching);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeCourseInstructor', self::FORM, $teaching);
        }
        $changed = $this->api->changeCourseInstructor($courseId, $token->person->id, new ChangeCourseInstructorRequest($active), $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeCourseInstructor', self::FORM, $teaching);
        }

        return $this->outcome->done($request, $teaching, $active ? 'Marked active' : 'Marked not active');
    }
}
