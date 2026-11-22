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

/**
 * `POST /portal/teaching/applications`: Submit, from Interested in teaching a course
 * ({@see ShowApplyToTeach}), which calls `applyToTeach` for the signed-in person (docs/design.md EVT-41)
 * with the key the form drew, so a second press applies once. A form with no course chosen, or What you
 * know about it left empty, is refused at its field with no call. A refusal goes back to the form in the server's words, at its
 * field, what was typed kept; done, Teaching says "Application sent" once.
 */
final readonly class ApplyToTeach
{
    /** The form's name on its page. */
    public const string FORM = 'applyToTeach';

    /** What Teaching says once the application is sent. */
    public const string SENT = 'Application sent';

    /** What the form says where no course is chosen. */
    public const string COURSE_NEEDED = 'Choose a course.';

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
        $backTo = $this->urls->route('portal.teaching.applications.new');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $note = trim(FormInput::text($request, 'note'));
        $applied = match (true) {
            $courseId === '' => self::notSent(self::COURSE_NEEDED, 'no course is chosen', 'courseId'),
            $note === '' => self::notSent(self::NOTE_NEEDED, 'what the person knows is empty', 'note'),
            default => $this->api->applyToTeach($token->personId, new ApplyToTeachRequest($courseId, $note), FormInput::text($request, IdempotencyKeys::FIELD)),
        };
        if ($applied instanceof Refusal) {
            return $this->outcome->refused($request, $applied, 'applyToTeach', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching'), self::SENT);
    }

    /**
     * The form's own refusal of a field left empty, made with no call.
     *
     * @param  string  $words  What the person reads, at the top and at the field.
     * @param  string  $why  What was left empty, for the log.
     * @param  string  $field  The field.
     */
    private static function notSent(string $words, string $why, string $field): Refusal
    {
        return new Refusal(new RefusalError(RefusalCode::Malformed->value, $words, "The frontend did not send the form: {$why}.", [$field => $words], null, null, null, null, null, null, null, null, null, null, null, null));
    }
}
