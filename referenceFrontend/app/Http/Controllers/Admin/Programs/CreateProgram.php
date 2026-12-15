<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/programs`: make a program (docs/design.md EVT-1, EVT-5, createProgram), with its name, its
 * description and the defaults it gives its classes. A default left empty is left out, so the program
 * gives none, and never sent as zero ({@see ProgramInput}). A price in another currency than the
 * organization's is refused by the API, on its field. The form carries the idempotency key its page drew,
 * so a second press makes no second program (API-4, R64).
 *
 * A picture chosen on the form ({@see ProgramPictureInput}) is set once the program is made. A file that did
 * not arrive is refused before anything is sent; a refusal of the program sends no picture and asks for
 * it again beside the field. Where the picture is refused once the program is made, the program's page
 * says in a notice that stays that its picture was not saved, in the server's words.
 *
 * Before the picture, the links typed on the form are set (setProgramLinks, {@see ProgramLinksInput}), after the
 * tax classes, with the version tag the last of them answered. Where they are refused, the program stands, and its
 * page says in a notice that stays that its links were not saved, in the server's words.
 *
 * Before the links, the tax class of the seat and of the materials fee of every class of it chosen on the
 * form apart from the class of its type is set ({@see ProgramTaxClasses::toSetOnNew()}), the seat first,
 * the first with the version tag the creation answered and each after with the tag the line before answered, where the form drew the fields and sent them.
 * A class chosen by a person known not to be allowed to set it, which the form draws disabled, is answered before
 * anything is sent, as its disabled select would be ({@see FormOutcome::notPermitted()}).
 * Where a class is refused, a reauthentication asked among them, the program stands: the picture is still
 * sent, and the browser goes on to the program's page, which says in a notice that stays that its tax classes
 * were not saved, in the server's words, beside the picture's own notice where it too was refused. The
 * picture goes with the program's version tag the creation answered, or, where a line's class was set, the tag
 * the last line's write answered.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreateProgram
{
    /** The form's name on its page. */
    public const string FORM = 'program';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The program's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of the picture as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     * @param  ProgramTaxClasses  $taxClasses  The tax class of the lines of every class of the new program.
     * @param  CurrentPerson  $access  Whether the person may set the program's links.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
        private ProgramTaxClasses $taxClasses,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $fixedType = FormInput::text($request, ProgramInput::TYPE);
        // A type the address fixed stays fixed when the form is drawn again.
        $backTo = $this->urls->route('admin.programs.create', $request->request->has('fixedType') && in_array($fixedType, ['class', 'event'], true) ? [ProgramInput::TYPE => $fixedType] : []);
        // A press of Add or Remove of a pricing level with script off draws the form again, saving nothing.
        $rows = $this->outcome->rowsChanged($request, self::FORM, $backTo);
        if ($rows !== null) {
            return $rows;
        }
        $picture = ProgramPictureInput::of($request, false, $this->uploads);
        if ($this->taxClasses->chosenOnNewWithoutPermission($request)) {
            return $this->outcome->notPermitted($request, self::FORM, $backTo);
        }
        $early = $picture->refusedBeforeSending();
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'createProgram', self::FORM, $backTo);
        }
        $program = (new ProgramInput($request))->toCreate();
        if ($program instanceof Refusal) {
            return $this->refused($request, $program, $picture, $backTo);
        }
        $made = $this->api->createProgram($program, FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->refused($request, $made, $picture, $backTo);
        }
        $page = $this->urls->route('admin.programs.show', ['programId' => $made->id]);
        $etag = $made->etag;
        foreach ($this->taxClasses->toSetOnNew($made->id, $request) as $chosen) {
            $classed = $this->api->setProgramTaxClass($made->id, $chosen['line'], $chosen['body'], $etag);
            if ($classed instanceof Refusal) {
                $this->outcome->keep(ProgramTaxClasses::NOT_SAVED, ['words' => $this->taxClasses->refusedOnNew($classed)]);
                break;
            }
            $etag = $classed->etag;
        }
        $links = $this->access->mayCall('setProgramLinks') ? ProgramLinksInput::toSet($request) : null;
        if ($links !== null && $links !== []) {
            $set = $this->api->setProgramLinks($made->id, ProgramLinksInput::toRequest($links), $etag);
            if ($set instanceof Refusal) {
                $this->outcome->keep(ProgramLinksInput::NOT_SAVED, ['words' => ProgramLinksInput::notSavedWords($this->refusals->forPerson($set, 'setProgramLinks')->message)]);
            } else {
                $etag = $set->etag;
            }
        }
        $sent = $picture->sendPicture($made->id, $etag, $this->api, $this->refusals);
        if ($sent instanceof ShownRefusal) {
            $this->outcome->keep(ProgramPictureInput::NOT_SAVED, ['words' => ProgramPictureInput::notSavedWords($sent->message)]);
        }

        return $this->outcome->to($page);
    }

    /**
     * Back to the form with the refusal of the program, and the picture asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refusal  The refusal, the form's own or the API's.
     * @param  ProgramPictureInput  $picture  The picture chosen.
     * @param  string  $backTo  The form's page.
     */
    private function refused(Request $request, Refusal $refusal, ProgramPictureInput $picture, string $backTo): RedirectResponse
    {
        $back = $this->outcome->refused($request, $refusal, 'createProgram', self::FORM, $backTo);
        $picture->chooseAgain($this->outcome, self::FORM);

        return $back;
    }
}
