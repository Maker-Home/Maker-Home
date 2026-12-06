<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\OfferToTeachRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/offers`: Submit, from Offer to teach ({@see ShowOfferToTeach}), which calls
 * `offerToTeach` for the signed-in person (docs/design.md EVT-18) with the key the form drew, so a second
 * press offers once. The form names a course (`courseId`) or a class (`eventId`), one of the two, and a
 * form that names both or neither is not found. For a course it sends the dates filled in, each read in
 * the organization's time zone as the admin's Accept reads a start, at least one required; for a class,
 * none. The note goes where one was typed. A refusal goes back to the form in the server's words, at its
 * field, what was typed kept; done, Classes says "Offer sent" once. A press of "+ Add date" or a date's
 * Remove sent with script off sends nothing and draws the form again with one row more or one row less
 * ({@see FormOutcome::rowsChanged()}).
 */
final readonly class OfferToTeach
{
    /** What a form that names neither a course nor a class, or both, is answered with. */
    public const string NOTHING_OFFERED = 'Choose a course or a class to offer to teach.';

    /** The form's name on its page. */
    public const string FORM = 'offerToTeach';

    /** What Classes says once the offer is sent. */
    public const string SENT = 'Offer sent';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who offers.
     * @param  OrganizationTime  $time  Reads the dates typed.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and Teaching.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private OrganizationTime $time,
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
        $eventId = FormInput::text($request, 'eventId');
        if (($courseId === '') === ($eventId === '')) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::Malformed->value, self::NOTHING_OFFERED), null, $this->urls->route('portal.classes'), []);
        }
        $backTo = $this->urls->route('portal.teaching.offers.new', $courseId !== '' ? ['courseId' => $courseId] : ['eventId' => $eventId]);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $body = $courseId !== '' ? $this->forCourse($request, $courseId) : self::forClass($request, $eventId);
        $offered = $body instanceof Refusal ? $body : $this->api->offerToTeach($token->person->id, $body, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($offered instanceof Refusal) {
            return $this->outcome->refused($request, $offered, 'offerToTeach', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.classes'), self::SENT);
    }

    /**
     * What an offer for a course asks the server, or the dates it cannot send, each marked.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $courseId  The course.
     */
    private function forCourse(Request $request, string $courseId): OfferToTeachRequest|Refusal
    {
        $typed = FormInput::group($request, 'starts');
        $starts = [];
        $faults = [];
        foreach ($typed as $at => $value) {
            $read = $this->time->fromField(is_string($value) ? $value : '', 'starts.'.$at);
            if ($read instanceof ShownRefusal) {
                $faults = [...$faults, ...$read->fields];
            } elseif ($read !== null) {
                $starts[] = $read;
            }
        }
        if ($starts === [] && $faults === []) {
            $faults['starts.'.(array_key_first($typed) ?? 0)] = 'Give a date and a time you can teach.';
        }
        if ($faults !== []) {
            return new Refusal(new RefusalError(RefusalCode::Malformed->value, 'Some fields aren\'t valid. Check them and try again.', 'The frontend did not send the form: the first date is missing or a date is not a date and time.', $faults, null, null, null, null, null, null, null, null, null, null, null, null));
        }

        return new OfferToTeachRequest(courseId: $courseId, starts: $starts, note: self::note($request));
    }

    /**
     * What an offer for a class asks the server.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The class.
     */
    private static function forClass(Request $request, string $eventId): OfferToTeachRequest
    {
        return new OfferToTeachRequest(eventId: $eventId, note: self::note($request));
    }

    /**
     * The note typed; left out where none was.
     *
     * @param  Request  $request  The form's request.
     */
    private static function note(Request $request): string|Omitted
    {
        $note = trim(FormInput::text($request, 'note'));

        return $note === '' ? Omitted::Field : $note;
    }
}
