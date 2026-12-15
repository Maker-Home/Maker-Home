<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Http\Controllers\Admin\Programs\ProgramPictureInput;
use App\Services\Admin\FormOutcome;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/new`: Next on New session's first step, the pick (docs/design.md EVT-1, W-39 step 1;
 * admin/sessions/pick.blade.php). With a program chosen, the browser goes on to the second step for it
 * (`GET /admin/sessions/new?program=`), which draws what is the program's and asks what is the session's own.
 * With New program… ({@see SessionInput::NEW_PROGRAM}), the program is made first (createProgram, of type
 * Event, with how people register among its fields), with its picture where one was chosen
 * (setProgramPicture), and the browser goes on the same way. A refusal of the program, or of the form before
 * anything is sent, comes back to the pick in the server's words, at its field where it names one, with what
 * was typed and the picture asked for again; nothing is made. A picture refused leaves the program made, and
 * the second step says so in a notice. The form carries an idempotency key for the program ({@see PROGRAM_KEY}),
 * so a second press makes no second program (API-4). Book an area (`hold`) is carried through, so the second
 * step stays Book an area, and the second step's Back leads to the pick ({@see CreateSession::PICKED}).
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class PickSessionProgram
{
    /** The form's name on its page. */
    public const string FORM = 'sessionProgram';

    /** The id of the pick's form, which the head's Next sends. */
    public const string FORM_ID = 'sessionPickForm';

    /** The field of the idempotency key a new program is made with. */
    public const string PROGRAM_KEY = 'programIdempotencyKey';

    /** What the pick says where no program was chosen. */
    public const string NO_PROGRAM = 'Choose a program, or New program….';

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  Reads what was typed, and gives the organization's currency.
     * @param  UrlGenerator  $urls  The pick's page and the second step's.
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
     * @param  Request  $request  The pick's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $hold = FormInput::text($request, 'hold') === '1';
        $backTo = $this->urls->route('admin.sessions.new', $hold ? ['hold' => '1'] : []);
        // A press of Add or Remove of a new program's pricing level with script off draws the pick again, saving nothing.
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $input = new SessionInput($request, $this->time);
        $programId = $input->program();
        if ($programId === null) {
            return $this->outcome->refused($request, SessionInput::faulted(['programId' => self::NO_PROGRAM]), 'createProgram', self::FORM, $backTo);
        }
        if (! $input->makesProgram()) {
            return $this->outcome->to($this->secondStep($programId, $hold));
        }
        $picture = ProgramPictureInput::of($request, false, $this->uploads);
        $early = $picture->refusedBeforeSending();
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'createProgram', self::FORM, $backTo);
        }
        $program = $input->toCreateProgram();
        if ($program instanceof Refusal) {
            return $this->refused($request, $program, $picture, $backTo);
        }
        $made = $this->api->createProgram($program, FormInput::text($request, self::PROGRAM_KEY));
        if ($made instanceof Refusal) {
            return $this->refused($request, $made, $picture, $backTo);
        }
        $sent = $picture->sendPicture($made->id, $made->etag, $this->api, $this->refusals);
        if ($sent instanceof ShownRefusal) {
            $this->outcome->keep(ProgramPictureInput::NOT_SAVED, ['words' => "The program's picture was not saved: ".rtrim($sent->message)." Add it on the program's page."]);
        }

        return $this->outcome->to($this->secondStep($made->id, $hold));
    }

    /**
     * Back to the pick with the refusal, and the picture asked for again.
     *
     * @param  Request  $request  The pick's request.
     * @param  Refusal  $refusal  The refusal, the form's own or the API's.
     * @param  ProgramPictureInput  $picture  The picture chosen.
     * @param  string  $backTo  The pick's page.
     */
    private function refused(Request $request, Refusal $refusal, ProgramPictureInput $picture, string $backTo): RedirectResponse
    {
        $back = $this->outcome->refused($request, $refusal, 'createProgram', self::FORM, $backTo);
        $picture->chooseAgain($this->outcome, self::FORM);

        return $back;
    }

    /**
     * The second step for a program: New session for it, or Book an area, whose Back leads to the pick.
     *
     * @param  string  $programId  The program's id.
     * @param  bool  $hold  Whether it is Book an area.
     */
    private function secondStep(string $programId, bool $hold): string
    {
        return $this->urls->route('admin.sessions.new', ['program' => $programId, CreateSession::PICKED => '1', ...($hold ? ['hold' => '1'] : [])]);
    }
}
