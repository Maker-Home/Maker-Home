<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\ApplyToTeachRequest;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `POST /portal/teaching/applications`: Submit, from I can teach that! ({@see ShowApplyToTeach}), which
 * calls `applyToTeach` for the signed-in person (docs/design.md EVT-41) with the key the form drew, so a
 * second press applies once. A form that names no course is not found, and one with What you know about
 * it left empty is refused with no call. A refusal goes back to the form in the server's words, at its
 * field, what was typed kept; done, Teaching says "Application sent" once.
 */
final readonly class ApplyToTeach
{
    /** The form's name on its page. */
    public const string FORM = 'applyToTeach';

    /** What Teaching says once the application is sent. */
    public const string SENT = 'Application sent';

    /** What the form says where What you know about it is left empty. */
    public const string NOTE_NEEDED = 'Say what you know about it.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who applies.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and Teaching.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $courseId = FormInput::text($request, 'courseId');
        if ($courseId === '') {
            throw new NotFoundHttpException;
        }
        $backTo = $this->urls->route('portal.teaching.applications.new', ['courseId' => $courseId]);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $note = trim(FormInput::text($request, 'note'));
        $applied = $note === ''
            ? new Refusal(new RefusalError(RefusalCode::Malformed->value, self::NOTE_NEEDED, 'The frontend did not send the form: what the person knows is empty.', ['note' => self::NOTE_NEEDED], null, null, null, null, null, null, null, null, null, null, null, null))
            : $this->api->applyToTeach($token->personId, new ApplyToTeachRequest($courseId, $note), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($applied instanceof Refusal) {
            return $this->outcome->refused($request, $applied, 'applyToTeach', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching'), self::SENT);
    }
}
