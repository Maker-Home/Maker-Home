<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\ProgramType;
use App\ApiClient\Refusal;
use App\ApiClient\RepeatSessionRequest;
use App\ApiClient\SetSessionInstructorsRequest;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\Pills;
use App\Support\Sessions\SessionLinkRows;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions`: make a session under its program (createSession, docs/design.md EVT-1, EVT-11, W-39,
 * W-54), a draft or a private one, from New session's second step as {@see SessionInput} reads it, and go on
 * to its page. The program is known as the page is drawn, the pick having chosen or made it
 * ({@see PickSessionProgram}), and is sent as a hidden field. A refusal, or one of the form before anything is
 * sent, comes back to the page it was sent from (New session, Duplicate, Book an area or Schedule a session)
 * in the server's words, at its field where it names one, with what was typed; nothing is made. The form
 * carries an idempotency key, so a second press, or a press again after an answer whose outcome is not known,
 * makes no second session (API-4).
 *
 * Where the session is posted when it is published follows its program's type, which readProgram answers
 * ({@see ListingChoices}). What a registration lets its holder into is sent with the session where the Access
 * group was switched off its program's and differs from what the page drew ({@see ChangeSession::accessToSet()}).
 * Once it is made, its links are set (setSessionLinks) where any was typed, then who teaches it
 * (setSessionInstructors) where any was named, each with the version tag the call before answered. A refusal
 * of either leaves the session made: the rest is sent, and the browser goes on to the session's page, which
 * shows the refusal above its sections as it shows a refusal of its Save, the links typed drawn again for
 * another Save, and the people picked to teach it named on its card Who teaches it as not added, to add there.
 *
 * Where the form's Repeat chose a rule, the session is repeated last (repeatSession, EVT-15), with the form's
 * repeat key ({@see REPEAT_KEY}). A rule that cannot be sent is refused with the rest of the form, before
 * anything is made. Where the repeat alone is refused, the session stands: the browser goes to its page,
 * which draws its times as created, the rule as sent and the refusal on Repeat, under the notice that the
 * session was created and does not repeat yet ({@see ChangeSession::TIMES_SAVED}), and whose Save sends the
 * repeat alone with the key it was sent with.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateSession
{
    /** The form's name on its page. */
    public const string FORM = 'session';

    /** The field of the idempotency key the repeat is sent with, apart from the session's own. */
    public const string REPEAT_KEY = 'repeatIdempotencyKey';

    /** The field that says the page was opened from the pick, whose Back leads there. */
    public const string PICKED = 'picked';

    /** The line of pills that names who teaches it, each pill sending a person's id. */
    public const string INSTRUCTORS = 'instructorIds';

    /** What the session's page says above its sections where the new session's repeat was refused. */
    public const string NOT_REPEATED = 'The session was created. It does not repeat yet.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the times typed.
     * @param  UrlGenerator  $urls  The session's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $from = FormInput::filled($request, 'fromSessionId');
        $programId = FormInput::filled($request, 'programId');
        $hold = FormInput::text($request, 'hold') === '1';
        $backTo = $this->urls->route('admin.sessions.new', $from !== null ? ['from' => $from] : [
            'program' => $programId ?? '',
            ...(FormInput::text($request, self::PICKED) === '1' ? [self::PICKED => '1'] : []),
            ...($hold ? ['hold' => '1'] : []),
        ]);
        // A press of Add or Remove of an area or a link with script off draws the form again, saving nothing.
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $input = new SessionInput($request, $this->time);
        $access = ChangeSession::accessToSet($request);
        // A program that cannot be read is refused in its words, never guessed.
        $isEvent = $this->isEvent($programId);
        $session = $access instanceof Refusal ? $access : ($isEvent instanceof Refusal ? $isEvent : $input->toCreate($access ?? Omitted::Field, $isEvent));
        $repeat = $input->repeats() ? $input->toRepeat($input->start()) : null;
        if ($programId === null) {
            return $this->outcome->to($this->urls->route('admin.sessions.new'));
        }
        if ($session instanceof Refusal) {
            return $this->outcome->refused($request, SessionInput::together($session, $repeat instanceof Refusal ? $repeat : null), 'createSession', self::FORM, $backTo);
        }
        if ($repeat instanceof Refusal) {
            return $this->outcome->refused($request, $repeat, 'createSession', self::FORM, $backTo);
        }
        $made = $this->api->createSession($programId, $session, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createSession', self::FORM, $backTo);
        }
        $page = $this->urls->route('admin.sessions.show', ['sessionId' => $made->id]);
        $etag = $made->etag;
        // The links and who teaches it, each its own call on the session just made; a refusal of either is kept,
        // and shown on the session's page once the rest is sent, with what was typed for it.
        $later = null;
        $links = SessionLinksInput::toSet($request);
        if ($links !== null && $links !== []) {
            $set = $this->api->setSessionLinks($made->id, SessionLinksInput::toRequest($links, Omitted::Field), $etag);
            if ($set instanceof Refusal) {
                $later = ['refusal' => $set, 'operation' => 'setSessionLinks', 'kept' => [SessionLinksInput::DRAWN, SessionLinkRows::FIELD]];
            } else {
                $etag = $set->etag;
            }
        }
        $instructors = self::instructors($request);
        if ($instructors !== []) {
            $set = $this->api->setSessionInstructors($made->id, new SetSessionInstructorsRequest($instructors), $etag);
            if ($set instanceof Refusal) {
                // The people picked are kept by name, so the session's page says who was not added.
                $later ??= ['refusal' => $set, 'operation' => 'setSessionInstructors', 'kept' => []];
                $later['kept'] = [...$later['kept'], self::INSTRUCTORS, Pills::NAMES];
            } else {
                $etag = $set->etag;
            }
        }
        if ($repeat instanceof RepeatSessionRequest) {
            $repeatKey = FormInput::text($request, self::REPEAT_KEY);
            $repeats = $this->api->repeatSession($made->id, $repeat, $repeatKey);
            if ($repeats instanceof Refusal) {
                $this->outcome->keep(ChangeSession::TIMES_SAVED, ['words' => self::NOT_REPEATED]);
                // The session's page sends the repeat again with the key it was sent with, where its outcome is not known.
                $request->replace([...$request->only([SessionInput::REPEAT, SessionInput::REPEAT_ENDS, SessionInput::MONTHLY, 'recurrence', ...($later['kept'] ?? [])]), IdempotencyKeys::FIELD => $repeatKey]);

                return $this->outcome->refused($request, ChangeSession::onRepeat($repeats), 'repeatSession', ChangeSession::FORM, $this->urls->route('admin.sessions.show', ['sessionId' => $made->id]));
            }
        }

        if ($later !== null) {
            // The session stands: its page shows the refusal as it shows one of its Save, with the links typed kept.
            $request->replace($request->only($later['kept']));

            return $this->outcome->refused($request, $later['refusal'], $later['operation'], ChangeSession::FORM, $page);
        }

        return $this->outcome->to($page);
    }

    /**
     * The people named to teach it, each once, in the order of their pills; none where the line was not sent.
     *
     * @param  Request  $request  The form's request.
     * @return list<string>
     */
    private static function instructors(Request $request): array
    {
        return array_values(array_unique(FormInput::values($request, self::INSTRUCTORS)));
    }

    /**
     * Whether the program chosen is of type Event, which posts its sessions by the session's defaults; the
     * refusal of its read where it cannot be read.
     *
     * @param  ?string  $programId  The program chosen; null for none.
     */
    private function isEvent(?string $programId): bool|Refusal
    {
        if ($programId === null) {
            return false;
        }
        $program = $this->api->readProgram($programId);

        return $program instanceof Refusal ? $program : $program->type === ProgramType::Event;
    }
}
