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
use App\Http\Controllers\Admin\Programs\PictureInput;
use App\Http\Controllers\Admin\Programs\ProgramPictureInput;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use App\Support\Kit\Pills;
use App\Support\Sessions\SessionLinkRows;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;

/**
 * `POST /admin/sessions`: make a session under its program (createSession, docs/design.md EVT-1, EVT-11, W-39,
 * W-54), a draft or a private one, from the form as {@see SessionInput} reads it, and go on to its page. The
 * field Program names the program, or New program… ({@see SessionInput::NEW_PROGRAM}), whose fields unfolded
 * on the same page: then one Create is a save of several calls (docs/codingStandards.md, Pages), the program
 * first (createProgram, of type Event), with its picture where one was chosen (setProgramPicture), and then
 * the session under it. A refusal of the program, or of the form before anything is sent, comes back to the
 * page it was sent from (New session, Duplicate, Book an area or Schedule a session) in the server's words,
 * at its field where it names one, with what was typed, the picture asked for again; nothing is made. Where
 * the program was made and the session is refused, the program stands: the browser goes to New session
 * for that program, which says the program was created and the session was not, with the refusal at its
 * field and the session's fields as typed, so Create sends the session alone. The form carries an
 * idempotency key for each create ({@see PROGRAM_KEY}), so a second press, or a press again after an answer
 * whose outcome is not known, makes no second program or session (API-4). A program's picture refused
 * leaves the program and the session made, and the session's page says so in a notice that stays.
 *
 * Where the session is posted when it is published follows its program's type: a session's for a new
 * program, and for one chosen the type readProgram answers ({@see ListingChoices}). What a registration lets
 * its holder into is sent with the session where the Access group differs from what the page drew
 * ({@see ChangeSession::accessToSet()}). Once it is made, its links are set (setSessionLinks) where any was
 * typed, then who teaches it (setSessionInstructors) where any was named, each with the version tag the call
 * before answered. A refusal of either leaves the session made: the rest is sent, and the browser goes on to
 * the session's page, which shows the refusal above its sections as it shows a refusal of its Save, the
 * links typed drawn again for another Save, and the people picked to teach it named on its card Instructors
 * as not added, to add there. With script off, Show the program's instructors ({@see SHOW_PROGRAM}) saves
 * nothing and draws the page again for the program chosen, with what was typed.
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

    /** The field of the idempotency key a new program is made with, apart from the session's own. */
    public const string PROGRAM_KEY = 'programIdempotencyKey';

    /** The button that, with script off, draws the page again for the program chosen, saving nothing. */
    public const string SHOW_PROGRAM = 'showProgram';

    /** The line of pills that names who teaches it, each pill sending a person's id. */
    public const string INSTRUCTORS = 'instructorIds';

    /** What the session's page says above its sections where the new session's repeat was refused. */
    public const string NOT_REPEATED = 'The session was created. It does not repeat yet.';

    /** What the form says where no program was chosen. */
    public const string NO_PROGRAM = 'Choose a program, or New program….';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads the times typed.
     * @param  UrlGenerator  $urls  The session's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of the picture as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $from = FormInput::filled($request, 'fromSessionId');
        $fixed = FormInput::filled($request, 'fixedProgram');
        $backTo = $this->urls->route('admin.sessions.new', match (true) {
            $from !== null => ['from' => $from],
            FormInput::text($request, 'hold') === '1' => ['hold' => '1'],
            $fixed !== null => ['program' => $fixed],
            default => [],
        });
        // A press of Add or Remove of a pricing level with script off draws the form again, saving nothing.
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        // Show the program's instructors with script off draws the form again for the program chosen, saving nothing.
        if ($request->request->has(self::SHOW_PROGRAM)) {
            return $this->outcome->shownAgain($request, self::FORM, $backTo, Arr::except($request->request->all(), ['_token', self::SHOW_PROGRAM]));
        }
        $input = new SessionInput($request, $this->time);
        $programId = $input->program();
        $makesProgram = $input->makesProgram();
        $picture = ProgramPictureInput::of($request, false, $this->uploads);
        $early = $makesProgram ? $picture->refusedBeforeSending() : null;
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'createProgram', self::FORM, $backTo);
        }
        $access = ChangeSession::accessToSet($request);
        $program = $makesProgram ? $input->toCreateProgram() : null;
        // A new program here is an event's; a program that cannot be read is refused in its words, never guessed.
        $isEvent = $makesProgram ? true : $this->isEvent($programId);
        $session = $access instanceof Refusal ? $access : ($isEvent instanceof Refusal ? $isEvent : $input->toCreate($access ?? Omitted::Field, $isEvent));
        $repeat = $input->repeats() ? $input->toRepeat($input->start()) : null;
        if ($programId === null) {
            return $this->refused($request, SessionInput::together(SessionInput::faulted(['programId' => self::NO_PROGRAM]), $session instanceof Refusal ? $session : null), $picture, false, $backTo);
        }
        if ($program instanceof Refusal) {
            return $this->refused($request, SessionInput::together($program, $session instanceof Refusal ? $session : null), $picture, true, $backTo);
        }
        if ($session instanceof Refusal) {
            return $this->refused($request, SessionInput::together($session, $repeat instanceof Refusal ? $repeat : null), $picture, $makesProgram, $backTo);
        }
        if ($repeat instanceof Refusal) {
            return $this->refused($request, $repeat, $picture, $makesProgram, $backTo);
        }
        $pictureWords = null;
        if ($program !== null) {
            $madeProgram = $this->api->createProgram($program, FormInput::text($request, self::PROGRAM_KEY));
            if ($madeProgram instanceof Refusal) {
                return $this->refused($request, $madeProgram, $picture, true, $backTo, 'createProgram');
            }
            $programId = $madeProgram->id;
            $sent = $picture->sendPicture($madeProgram->id, $madeProgram->etag, $this->api, $this->refusals);
            if ($sent instanceof ShownRefusal) {
                $pictureWords = "The program's picture was not saved: ".rtrim($sent->message)." Add it on the program's page.";
            }
        }
        $made = $this->api->createSession($programId, $session, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            if ($program === null) {
                return $this->refused($request, $made, $picture, false, $backTo);
            }
            // The program stands: New session for it says so, and Create sends the session alone.
            $request->merge(['programId' => $programId]);

            // Book an area stays Book an area, so nothing is posted.
            $again = FormInput::text($request, 'hold') === '1' ? ['program' => $programId, 'hold' => '1'] : ['program' => $programId];

            return $this->outcome->partlyDone($request, $this->refusals->forPerson($made, 'createSession'), self::FORM, $this->urls->route('admin.sessions.new', $again),
                self::programMade($program->name, $pictureWords), true, [PictureInput::FILE_FIELD]);
        }
        if ($pictureWords !== null) {
            $this->outcome->keep(ProgramPictureInput::NOT_SAVED, ['words' => $pictureWords]);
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
     * The words New session says above its fields where the program was made and the session was not.
     *
     * @param  string  $name  The program's name.
     * @param  ?string  $pictureWords  What is said of its picture refused; null where none was.
     */
    public static function programMade(string $name, ?string $pictureWords): string
    {
        return 'The program '.$name.' was created. The session was not: Create sends it again.'.($pictureWords === null ? '' : ' '.$pictureWords);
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

    /**
     * Back to the form with the refusal, and, where a new program was asked, its picture asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refusal  The refusal, the form's own or the API's.
     * @param  ProgramPictureInput  $picture  The picture chosen.
     * @param  bool  $makesProgram  Whether a new program was asked, which alone takes a picture.
     * @param  string  $backTo  The form's page.
     * @param  string  $operation  The call refused.
     */
    private function refused(Request $request, Refusal $refusal, ProgramPictureInput $picture, bool $makesProgram, string $backTo, string $operation = 'createSession'): RedirectResponse
    {
        $back = $this->outcome->refused($request, $refusal, $operation, self::FORM, $backTo);
        if ($makesProgram) {
            $picture->chooseAgain($this->outcome, self::FORM);
        }

        return $back;
    }
}
