<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeSessionRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\ApiClient\RepeatedSessions;
use App\ApiClient\RepeatSessionRequest;
use App\ApiClient\Session;
use App\ApiClient\SessionAccessInput;
use App\ApiClient\SessionPayArrangement;
use App\ApiClient\SessionRange;
use App\ApiClient\SessionState;
use App\ApiClient\SetSessionLinksRequest;
use App\Http\Controllers\Admin\InstructorPay\PayArrangementInput;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Sessions\SessionAccessFields;
use App\Support\Admin\Sessions\TermsForm;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/sessions/{sessionId}`: the Save of the session's page, which is its form (docs/design.md W-39
 * step 5, EVT-15, EVT-34, D317; {@see ShowSession}), sending only what was typed otherwise than the form was
 * drawn with; a form sent with nothing changed calls nothing. Its program's facts are no field of it: they
 * are changed on the program (EVT-1). Its calls go in one order, each with the version tag the call before it
 * answered ({@see SeveralCallSave}):
 *
 * 1. The session's own facts (changeSession, {@see SessionInput}): whether it is private, its note, its
 *    terms, guests and when a seat frees, with what a registration lets its holder into
 *    ({@see SessionAccessFields}) among them, sent whole where it differs from what the form drew, and its
 *    times, areas and location (EVT-15, EVT-25) where a time, an area or the place differs from what the
 *    form drew ({@see SessionInput::timesChanged()}), with the reason for a published session. It follows
 *    the range chosen. Where the switch Use the program's terms, or Use the program's access, was turned on,
 *    the program is read and its terms, or its arrangement, as they stand now are sent in their place.
 *    A double booking saves nothing: the page comes back with the server's words at the
 *    place and Book anyway beside them, which sends the form again with the double booking allowed.
 * 2. Its links (setSessionLinks, EVT-11, {@see SessionLinksInput}), the list whole, where the group Links was
 *    drawn and the list sent differs from the one drawn. It follows the range chosen, as the facts do, and
 *    a refusal of the range, or of a range the person may not set every session of, is drawn at the choice
 *    ({@see linksOnTheRange()}).
 * 3. How the instructors of a session of a class are paid (INS-3, {@see PayArrangementInput}), where the group
 *    Instructor pay was drawn and changed, and only while This session is chosen: setSessionPayArrangement
 *    with the chosen type's fields alone and each instructor's percent, or clearSessionPayArrangement where
 *    From the program was ticked on a session that had its own. Its answer carries no tag of the session.
 * 4. How it repeats (repeatSession), where a rule is chosen on a session of no run, last, so its repeats take
 *    everything above, with the form's idempotency key; it takes no tag. A session of a run draws its rule
 *    disabled and sends none.
 *
 * For a session of a run, the facts, the access, the times and the links go to this session, this and
 * following sessions, or all sessions of the run, as the form's choice sent it (EVT-15). Each group is read
 * only where {@see SessionFieldsOpen} says it is open to the person, the one place the page asks too: the
 * times, the location, the repeat, the session's own fields, its access and where it is posted for a person
 * who may change the session, the pay for one who may set it, and the links where the session's answer says
 * the person may set them, read again for that where the links are sent. The page draws each disabled for
 * anyone else. A change of a group posted anyway by a person known not to be allowed it is answered as its
 * disabled controls would be, and nothing is sent ({@see FormOutcome::notPermitted()}); where nothing is
 * known, a group closed on the page is not read. A time, a place or a rule, a window or a door's time that
 * cannot be sent, and an amount or a percent of the pay that cannot be read, are refused before anything is
 * sent. A refusal with nothing saved yet comes back to the session's page in the server's words, with what
 * was typed; one after an earlier call saved comes back with the refusal at its field and the line that the
 * other changes were saved, or that some were and the rest is to be sent again, with what was typed where it
 * was not saved, and otherwise drawn from the session as it now stands
 * ({@see SeveralCallSave::refusedAfterSaving()}); where the times were saved, they are drawn as saved
 * ({@see TIMES_SAVED}), and the form says they were, and, for a published session, that the people
 * registered were told. A press of "+ Add area" or an area's Remove sent with script off saves nothing and
 * draws the form again with one row more or one row less ({@see FormOutcome::rowsChanged()}).
 */
final readonly class ChangeSession
{
    /** The form's name on its page. */
    public const string FORM = 'eventFacts';

    /**
     * The name under which the form keeps, for its next drawing, that its times and location were saved, so
     * that they are drawn as the session now holds them; with `words`, what it then says above it.
     */
    public const string TIMES_SAVED = 'eventTimesSaved';

    /** What the form says, above a later refusal, where the times and location of a session not published were saved. */
    public const string TIMES_SAVED_WORDS = 'The times and location were saved.';

    /** What it says where those of a published session were saved, of which the server has told the people registered. */
    public const string TIMES_SAVED_TOLD = 'The times and location were saved, and the people registered were told of the change.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Gives the organization's currency, and reads the times typed.
     * @param  UrlGenerator  $urls  The session's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     * @param  SessionFieldsOpen  $open  Which groups of the form are open to the person.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private SessionFieldsOpen $open,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $page = $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...OpenedFrom::keptOrSent($request)]);
        $form = $page;
        $manages = $this->open->own();
        $pressed = FormInput::text($request, SessionInput::SAVE_RANGE);
        if ($pressed !== '') {
            // The Save pressed says which sessions, whatever the choice says.
            $request->merge([SessionInput::RANGE => $pressed]);
        }
        $input = new SessionInput($request, $this->time);
        $rows = $this->outcome->rowsChanged($request, self::FORM, $form);
        if ($rows !== null) {
            return $rows;
        }
        if ($this->postedWithoutPermission($request, $input)) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeSession', self::FORM, $form);
        }
        $times = $manages && $input->timesDrawn();
        $repeat = $times && $input->repeats() ? $input->toRepeat($input->start()) : null;
        // A switch turned on takes the program's terms or access as they stand now, read once for both.
        $termsOn = $manages && $input->turnedOn(TermsForm::FOLLOWS, SessionInput::TERMS_FOLLOW);
        $accessOn = $manages && $input->turnedOn(SessionInput::ACCESS_FOLLOWS, SessionInput::ACCESS_FOLLOWS);
        $program = ($termsOn || $accessOn) && $input->drawnProgram() !== null ? $this->api->readProgram($input->drawnProgram()) : null;
        if ($program instanceof Refusal) {
            return $this->unsendable($request, $program, 'readProgram', $form);
        }
        $access = match (true) {
            ! $manages => null,
            $accessOn && $program?->access !== null => SessionAccessFields::toInput(SessionAccessFields::ofAnswer($program->access)),
            default => self::accessToSet($request),
        };
        if ($access instanceof Refusal) {
            return $this->unsendable($request, $access, 'changeSession', $form);
        }
        $programTerms = $termsOn && $program !== null ? [
            TermsForm::CLOSES => $program->registrationClosesHoursBefore,
            TermsForm::CANCEL => $program->cancelHoursBefore,
            TermsForm::FEE => $program->cancellationFeePercent,
        ] : null;
        $change = $manages ? $input->toChange($access ?? Omitted::Field, $times, $programTerms) : null;
        if ($change instanceof Refusal) {
            return $this->unsendable($request, SessionInput::together($change, $repeat instanceof Refusal ? $repeat : null), 'changeSession', $form);
        }
        if ($repeat instanceof Refusal) {
            return $this->unsendable($request, $repeat, 'repeatSession', $form);
        }
        $links = $this->linksToSet($request, $input, $sessionId);
        if ($links === false) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        if ($links instanceof Refusal) {
            return $this->unsendable($request, $links, 'setSessionLinks', $form);
        }
        $pay = $this->payToSet($request, $input);
        if ($pay instanceof Refusal) {
            return $this->unsendable($request, $pay, 'setSessionPayArrangement', $form);
        }
        $save = new SeveralCallSave($etag, count(array_filter([$change, $links, $pay, $repeat], static fn (mixed $call): bool => $call !== null)));
        $timesSaved = null;
        if ($change !== null) {
            $changed = null;
            $refused = $save->call(function (string $tag) use ($sessionId, $change, &$changed): Refusal|string {
                $changed = $this->api->changeSession($sessionId, $change, $tag);

                return self::tagOf($changed);
            });
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'changeSession', $form, null);
            }
            if (self::movesTimes($change)) {
                $timesSaved = $changed instanceof Session && $changed->state === SessionState::Published ? self::TIMES_SAVED_TOLD : self::TIMES_SAVED_WORDS;
            }
        }
        if ($links !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setSessionLinks($sessionId, $links, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, self::linksOnTheRange($refused, $links), 'setSessionLinks', $form, $timesSaved);
            }
        }
        if ($pay !== null) {
            $operation = $pay->fromProgram ? 'clearSessionPayArrangement' : 'setSessionPayArrangement';
            $refused = $save->call(fn (string $tag): Refusal|string => self::payTagOf($pay->fromProgram ? $this->api->clearSessionPayArrangement($sessionId, $tag) : $this->api->setSessionPayArrangement($sessionId, $pay->toSession(), $tag), $tag));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, $operation, $form, $timesSaved);
            }
        }
        $repeated = null;
        if ($repeat instanceof RepeatSessionRequest) {
            // It takes no tag, so it answers the save the tag it was given; a refusal of it keeps what was typed.
            $made = null;
            $refused = $save->call(function (string $tag) use ($sessionId, $repeat, $request, &$made): Refusal|string {
                $made = $this->api->repeatSession($sessionId, $repeat, FormInput::text($request, IdempotencyKeys::FIELD));

                return $made instanceof Refusal ? $made : $tag;
            });
            if ($refused !== null) {
                return $this->refusedLater($request, $save, self::onRepeat($refused), 'repeatSession', $form, $timesSaved);
            }
            $repeated = $made instanceof RepeatedSessions ? self::repeated($repeat, $made) : null;
        }

        $saved = $change !== null || $links !== null || $pay !== null || $repeated !== null;

        return $this->outcome->done($request, $page, $saved ? 'Session saved' : 'Nothing changed');
    }

    /**
     * What the page says once the repeats are made: how many sessions were created, or, for a repeat that
     * never ends, that the session now repeats.
     *
     * @param  RepeatSessionRequest  $repeat  The repeat sent.
     * @param  RepeatedSessions  $made  The sessions the API made.
     */
    public static function repeated(RepeatSessionRequest $repeat, RepeatedSessions $made): string
    {
        $count = count($made->items);
        $endless = ! is_int($repeat->recurrence->count) && ! is_string($repeat->recurrence->until);

        return $endless ? 'The session now repeats.' : 'Created '.($count === 1 ? '1 session' : $count.' sessions').'.';
    }

    /**
     * A refusal of the repeat, a sentence that names no field drawn on Repeat, where the form draws it; a
     * double booking, which the form draws at the place, as it came.
     *
     * @param  Refusal  $refusal  The API's refusal of repeatSession.
     */
    public static function onRepeat(Refusal $refusal): Refusal
    {
        $error = $refusal->error;
        if ($error->fields !== [] || $error->code === RefusalCode::AreaClash->value) {
            return $refusal;
        }

        return self::withFields($refusal, [SessionInput::REPEAT => $error->message]);
    }

    /**
     * Whether a change sends the session's times, its areas or its place, of which a published session's people
     * are told.
     *
     * @param  ChangeSessionRequest  $change  The change sent.
     */
    private static function movesTimes(ChangeSessionRequest $change): bool
    {
        return ! $change->startsAt instanceof Omitted || ! $change->endsAt instanceof Omitted || ! $change->areas instanceof Omitted || ! $change->place instanceof Omitted;
    }

    /**
     * A refusal of the links, where it refuses a range of the run because the person may not set the links
     * of every session of it, drawn at the choice of sessions in the server's words, since This session may still
     * be theirs to set; any other as it came, its fields named as the form names them.
     *
     * @param  Refusal  $refusal  The API's refusal of setSessionLinks.
     * @param  SetSessionLinksRequest  $sent  What was sent.
     */
    private static function linksOnTheRange(Refusal $refusal, SetSessionLinksRequest $sent): Refusal
    {
        $error = $refusal->error;
        if ($error->code !== RefusalCode::PermissionMissing->value || ! $sent->range instanceof SessionRange || $error->fields !== []) {
            return $refusal;
        }

        return self::withFields($refusal, [SessionInput::RANGE => $error->message]);
    }

    /**
     * The same refusal with its fields put in place of its own.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  array<string, string>  $fields  The fields at fault, as the form names them.
     */
    private static function withFields(Refusal $refusal, array $fields): Refusal
    {
        $error = $refusal->error;

        return new Refusal(new RefusalError($error->code, $error->message, $error->devMessage, $fields, $error->permission, $error->audience, $error->certifications,
            $error->checkIn, $error->linked, $error->changeRequest, $error->seatFree, $error->reason, $error->total, $error->registrations, $error->blockedUntil, $error->opensAt));
    }

    /**
     * Whether the form sends a change of a group the person is known not to be allowed to make
     * ({@see SessionFieldsOpen}, {@see CurrentPerson::knownNotPermitted()}): the times, the repeat, the session's
     * own fields or its access without `changeSession`, or a class's pay without `setSessionPayArrangement`. Each group is drawn disabled
     * for such a person, so a browser sends none of it; one that arrives anyway, sent by hand or from a page
     * drawn before the person's role changed, is answered as its disabled control would be, before anything
     * is sent, so no part of what was typed is left out without a word. Where nothing is known, each group is
     * read as {@see SessionFieldsOpen} says, and the server answers what is sent. The links, whose permission
     * the session's answer gives, are judged where they are read ({@see linksToSet()}).
     *
     * @param  Request  $request  The form's request.
     * @param  SessionInput  $input  The form's fields.
     */
    private function postedWithoutPermission(Request $request, SessionInput $input): bool
    {
        if ($this->open->ownKnownNotPermitted()) {
            $ownSent = $request->request->has('note');
            if (($input->timesDrawn() && ($input->timesChanged() || $input->repeats()))
                || self::accessToSet($request) !== null
                || ($ownSent && $input->toChange() !== null)) {
                return true;
            }
        }

        return PayArrangementInput::sent($request) && $this->open->payKnownNotPermitted() && PayArrangementInput::from($request, true)->changed();
    }

    /**
     * What a registration lets its holder into, to send among the facts: the Access group read whole where
     * the form drew it, its switch Use the program's access is off, and what was sent differs from what the
     * form drew; the new session's page ({@see CreateSession}) sends it so too.
     *
     * @param  Request  $request  The form's request.
     * @return SessionAccessInput|Refusal|null Malformed, on its field, for a window or a door's time that cannot
     *                                         be sent; null where there is nothing to send.
     */
    public static function accessToSet(Request $request): SessionAccessInput|Refusal|null
    {
        // Switched to the program's, its rows are drawn disabled and send nothing.
        if (FormInput::text($request, SessionInput::ACCESS_FOLLOWS) === '1' || ! SessionAccessFields::drawn($request)) {
            return null;
        }
        $read = SessionAccessFields::read($request, SessionAccessFields::GROUP.'.');
        if ($read instanceof Refusal) {
            return $read;
        }
        $drawn = FormInput::group($request, SessionAccessFields::GROUP)[SessionAccessFields::DRAWN] ?? null;

        return is_string($drawn) && $drawn === SessionAccessFields::signature($read) ? null : SessionAccessFields::toInput($read);
    }

    /**
     * The links to send, whole ({@see SessionLinksInput::toSet()}), with the range the form's choice names,
     * where the links are open to the person: the session is read again for its answer of whether they may set
     * them ({@see SessionFieldsOpen::links()}), only where a list that differs was sent. Where the answer says
     * they may not, the group was drawn disabled, and a list sent anyway is answered as its disabled controls
     * would be, before anything is sent.
     *
     * @param  Request  $request  The form's request.
     * @param  SessionInput  $input  The form's other fields, the range chosen among them.
     * @param  string  $sessionId  The session's id.
     * @return SetSessionLinksRequest|Refusal|false|null Malformed, on its field, for a range that cannot be sent;
     *                                                   false where the session's answer says the person may not set
     *                                                   the links; null where there is nothing to send.
     */
    private function linksToSet(Request $request, SessionInput $input, string $sessionId): SetSessionLinksRequest|Refusal|false|null
    {
        $rows = SessionLinksInput::toSet($request);
        if ($rows === null) {
            return null;
        }
        $session = $this->api->readSession($sessionId);
        if (! $session instanceof Session || $session->state === SessionState::Canceled) {
            return null;
        }
        if (! SessionFieldsOpen::links($session)) {
            return false;
        }
        $range = $input->range();

        return $range instanceof Refusal ? $range : SessionLinksInput::toRequest($rows, $range);
    }

    /**
     * How the instructors of a class are paid, to send: the group Instructor pay where the form drew it, the
     * person may set it, which it draws for a session of a class alone,
     * This session is the range chosen or no range is asked, and what was sent differs from what the form drew.
     * From the program ticked clears the session's own; otherwise the fields are set.
     *
     * @param  Request  $request  The form's request.
     * @param  SessionInput  $input  The form's other fields.
     * @return PayArrangementInput|Refusal|null Malformed, on its field, for an amount or a percent that cannot
     *                                          be sent; null where there is nothing to send.
     */
    private function payToSet(Request $request, SessionInput $input): PayArrangementInput|Refusal|null
    {
        $range = $input->range();
        if (! PayArrangementInput::sent($request) || ! $this->open->pay()
            || ($range instanceof SessionRange && $range !== SessionRange::ThisSession)) {
            return null;
        }
        $pay = PayArrangementInput::from($request, true);
        if (! $pay->changed()) {
            return null;
        }

        return $pay->unsendable() ?? $pay;
    }

    /**
     * Where what was typed cannot be sent: back to the form with what was typed, nothing sent; a picture
     * chosen is asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refused  The refusal, `invalidArgument` on its field.
     * @param  string  $operation  The operation it would have gone to.
     * @param  string  $form  The form's page.
     */
    private function unsendable(Request $request, Refusal $refused, string $operation, string $form): RedirectResponse
    {
        return $this->outcome->refused($request, $refused, $operation, self::FORM, $form);
    }

    /**
     * Where the times, the facts, the access, the links, the pay or the repeat are refused: back to the form,
     * with the line that the other changes were saved where an earlier call saved
     * ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise with what was typed; a picture chosen is
     * asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $form  The form's page.
     * @param  ?string  $timesSaved  Where the times and location were saved before it, what the form then says
     *                               of them ({@see keepTimesSaved()}); null where they were not.
     */
    private function refusedLater(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $form, ?string $timesSaved): RedirectResponse
    {
        $this->keepTimesSaved($timesSaved);

        return $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), self::FORM, $form)
            ?? $this->outcome->refused($request, $refused, $operation, self::FORM, $form);
    }

    /**
     * Keep, for the form's next drawing, that its times and location were saved, so that they are drawn as
     * the session now holds them and not as typed, which a second press would send again, and the words the
     * form then says of them above the refusal.
     *
     * @param  ?string  $timesSaved  What the form says of the times saved; null where they were not saved.
     */
    private function keepTimesSaved(?string $timesSaved): void
    {
        if ($timesSaved !== null) {
            $this->outcome->keep(self::TIMES_SAVED, ['saved' => '1', 'words' => $timesSaved]);
        }
    }

    /**
     * What a call of the pay answers the save: its refusal, its fields put on the group's; or, where it was
     * saved, the tag it was sent with, since its answer carries no tag of the session. Only the repeat, which
     * takes no tag, follows it.
     *
     * @param  SessionPayArrangement|Refusal  $result  The API's answer.
     * @param  string  $sent  The tag the call was sent with.
     */
    private static function payTagOf(SessionPayArrangement|Refusal $result, string $sent): Refusal|string
    {
        return $result instanceof Refusal ? PayArrangementInput::onItsFields($result) : $sent;
    }

    /**
     * The version tag an answer carries, or its refusal.
     *
     * @param  Session|Refusal  $result  The API's answer.
     */
    private static function tagOf(Session|Refusal $result): Refusal|string
    {
        return $result instanceof Refusal ? $result : $result->etag;
    }
}
