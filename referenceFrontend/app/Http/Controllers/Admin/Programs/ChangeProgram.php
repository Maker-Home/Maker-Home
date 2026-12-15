<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiClient;
use App\ApiClient\Program;
use App\ApiClient\Refusal;
use App\ApiClient\SetProgramPayArrangementRequest;
use App\Http\Controllers\Admin\InstructorPay\PayArrangementInput;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListUrl;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/programs/{programId}`: save the program's page, which is its form (docs/design.md EVT-1, EVT-5, INS-3),
 * sending only what was typed otherwise than the form was drawn with; a form sent with nothing changed calls
 * nothing. Its calls go in one order, each with the version tag the call before it answered
 * ({@see SeveralCallSave}):
 *
 * 1. The tax class of the seat and of the materials fee of every class of it, each where the form drew it and
 *    the class chosen is not the one drawn ({@see ProgramTaxClasses}). It asks a recent reauthentication, so
 *    it goes first and nothing is saved before its dialog, drawn over the form, whose one answer sends the
 *    form again.
 * 2. Its name, description and defaults (changeProgram, {@see ProgramInput::toChange()}), a default emptied
 *    sent as null, which takes it away, with the documents it carries, whole, where their ticks or their
 *    order changed (CNT-7). No class already made from the program changes: each kept what it took when it was
 *    made, as the API says.
 * 3. Its links (setProgramLinks, EVT-11, {@see ProgramLinksInput}), the list whole, where the card Links was
 *    drawn and its rows differ from what it was drawn with.
 * 4. Its picture ({@see ProgramPictureInput}): a file chosen is set, the tick removes it.
 * 5. How the instructors of every class of it are paid (setProgramPayArrangement,
 *    {@see PayArrangementInput}), the chosen type's fields alone, where the group Instructor pay was drawn and
 *    changed. Its answer carries no tag of the program, so it is the last call.
 *
 * Its own fields, its tax classes and its picture are sent only for a person who may call `changeProgram`, its
 * links only for one who may call `setProgramLinks`, a tax
 * class only for one who may also set it, and the pay only for one who may set it: the form draws each disabled
 * for anyone else, so nothing of it arrives. A change of one posted anyway by a person known not to be allowed
 * it is answered as its disabled control would be, and nothing is sent ({@see FormOutcome::notPermitted()}). A program has no From the program, so a box posted anyway is not read
 * either. A file that did not arrive, a file with the tick, and an amount or a percent of the pay that cannot
 * be read are refused before anything is sent. A refusal with nothing saved yet comes back to the form in the
 * server's words, with what was typed, the picture's alone too; one after an earlier call saved comes back
 * with the refusal at its field and the line that the other changes were saved, or that some were and the
 * rest is to be sent again where a call or the picture was still to come, with what was typed where it was
 * not saved, and otherwise drawn from the program as it now stands
 * ({@see SeveralCallSave::refusedAfterSaving()}).
 */
final readonly class ChangeProgram
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The program's page, which is its form, where a save and a refusal come back to.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     * @param  ProgramTaxClasses  $taxClasses  The tax class of the lines of every class of it.
     * @param  CurrentPerson  $access  Whether the person may manage programs, and set the pay.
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
     * @param  string  $programId  The program's id, from the path.
     */
    public function __invoke(Request $request, string $programId): RedirectResponse
    {
        $page = $this->urls->route('admin.programs.show', ['programId' => $programId, ...OpenedFrom::keptOrSent($request)]);
        // A press of Add or Remove of a pricing level with script off draws the form again, saving nothing.
        $rows = $this->outcome->rowsChanged($request, CreateProgram::FORM, $page);
        if ($rows !== null) {
            return $rows;
        }
        $manages = $this->access->mayCall('changeProgram');
        $picture = ProgramPictureInput::of($request, true, $this->uploads);
        if ($this->postedWithoutPermission($request, $picture)) {
            return $this->outcome->notPermitted($request, CreateProgram::FORM, $page);
        }
        $early = $manages ? $picture->refusedBeforeSending() : null;
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'changeProgram', CreateProgram::FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeProgram', CreateProgram::FORM, $page);
        }
        $change = $manages ? (new ProgramInput($request))->toChange() : null;
        if ($change instanceof Refusal) {
            return $this->unsendable($request, $change, 'changeProgram', $page, $picture);
        }
        $pay = $this->payToSet($request);
        if ($pay instanceof Refusal) {
            return $this->unsendable($request, $pay, 'setProgramPayArrangement', $page, $picture);
        }
        $lines = $manages ? $this->taxClasses->toSetOnChange($request) : [];
        $links = $this->access->mayCall('setProgramLinks') ? ProgramLinksInput::toSet($request) : null;
        $save = new SeveralCallSave($etag, count($lines) + ($change === null ? 0 : 1) + ($links === null ? 0 : 1) + ($pay === null ? 0 : 1), $manages && $picture->toSend() ? 1 : 0);
        foreach ($lines as $chosen) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setProgramTaxClass($programId, $chosen['line'], $chosen['body'], $tag)));
            if ($refused !== null) {
                $back = $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson(TaxClassChoices::onItsField($refused, $chosen['line'], $chosen['level']), 'setProgramTaxClass'), CreateProgram::FORM, $page)
                    ?? $this->taxClasses->refusedOnForm($request, $refused, $chosen['line'], $programId, CreateProgram::FORM, $page, $chosen['level']);
                $picture->chooseAgain($this->outcome, CreateProgram::FORM);

                return $back;
            }
        }
        if ($change !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changeProgram($programId, $change, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'changeProgram', $page, $picture);
            }
        }
        if ($links !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setProgramLinks($programId, ProgramLinksInput::toRequest($links), $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'setProgramLinks', $page, $picture);
            }
        }
        $savedBefore = $save->saved();
        $sent = $manages ? $picture->sendTagged($programId, $save->etag(), $this->api, $this->refusals) : null;
        if ($sent instanceof ShownRefusal) {
            return $save->fileRefusedAfterSaving($request, $this->outcome, $sent, CreateProgram::FORM, $page)
                ?? $this->outcome->refusedShown($request, $sent, CreateProgram::FORM, $page);
        }
        if ($sent !== null) {
            $save->fileSaved($sent['etag']);
        }
        if ($pay !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => $this->setPay($programId, $pay, $tag));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'setProgramPayArrangement', $page, null);
            }
        }

        return $this->outcome->done($request, $page, $savedBefore || $pay !== null || $sent !== null ? 'Program saved' : 'Nothing changed');
    }

    /**
     * Whether the form sends a change of a part the person is known not to be allowed to make
     * ({@see CurrentPerson::knownNotPermitted()}): its own fields or its picture without `changeProgram`, its links
     * without `setProgramLinks`, a tax
     * class without `setProgramTaxClass`, or the pay without `setProgramPayArrangement`. Each part is drawn
     * disabled for such a person, so a browser sends none of it; one that arrives anyway, sent by hand or from
     * a page drawn before the person's role changed, is answered as its disabled control would be, before
     * anything is sent, so no part of what was typed is left out without a word. Where nothing is known, the
     * parts are read as the person's permissions on the page say, and the server answers what is sent.
     *
     * @param  Request  $request  The form's request.
     * @param  ProgramPictureInput  $picture  The picture part.
     */
    private function postedWithoutPermission(Request $request, ProgramPictureInput $picture): bool
    {
        $ownSent = is_array($request->request->all()[ProgramInput::DRAWN] ?? null) || $request->request->has('name');
        if ($this->access->knownNotPermitted('changeProgram')
            && ($picture->toSend() || ($ownSent && (new ProgramInput($request))->toChange() !== null) || $this->taxClasses->toSetOnChange($request) !== [])) {
            return true;
        }
        if ($this->access->knownNotPermitted('setProgramLinks') && ProgramLinksInput::toSet($request) !== null) {
            return true;
        }
        if (PayArrangementInput::sent($request) && $this->access->knownNotPermitted('setProgramPayArrangement') && PayArrangementInput::from($request, false)->changed()) {
            return true;
        }

        return $this->taxClasses->knownNotPermitted() && $this->taxClasses->toSetOnChange($request) !== [];
    }

    /**
     * How the instructors are paid, to send: the group Instructor pay where the form drew it, the person may
     * set it, and what was sent differs from what the form drew.
     *
     * @param  Request  $request  The form's request.
     * @return SetProgramPayArrangementRequest|Refusal|null Malformed, on its field, for an amount or a percent
     *                                                      that cannot be sent; null where there is nothing to send.
     */
    private function payToSet(Request $request): SetProgramPayArrangementRequest|Refusal|null
    {
        if (! PayArrangementInput::sent($request) || ! $this->access->mayCall('setProgramPayArrangement')) {
            return null;
        }
        $pay = PayArrangementInput::from($request, false);
        if (! $pay->changed()) {
            return null;
        }

        return $pay->unsendable() ?? $pay->toProgram();
    }

    /**
     * Set the arrangement. Its answer carries no tag of the program, so the tag sent is answered back: it is
     * the last call of the save, and nothing goes with it after.
     *
     * @param  string  $programId  The program.
     * @param  SetProgramPayArrangementRequest  $pay  The arrangement.
     * @param  string  $tag  The tag the call before answered.
     * @return Refusal|string The refusal, its fields put on the group's; the tag sent where it was set.
     */
    private function setPay(string $programId, SetProgramPayArrangementRequest $pay, string $tag): Refusal|string
    {
        $set = $this->api->setProgramPayArrangement($programId, $pay, $tag);

        return $set instanceof Refusal ? PayArrangementInput::onItsFields($set) : $tag;
    }

    /**
     * Where what was typed cannot be sent: back to the form with what was typed, nothing sent; a picture
     * chosen is asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  Refusal  $refused  The refusal, `invalidArgument` on its field.
     * @param  string  $operation  The operation it would have gone to.
     * @param  string  $form  The program's page, which is its form.
     * @param  ProgramPictureInput  $picture  The picture part.
     */
    private function unsendable(Request $request, Refusal $refused, string $operation, string $form, ProgramPictureInput $picture): RedirectResponse
    {
        $back = $this->outcome->refused($request, $refused, $operation, CreateProgram::FORM, $form);
        $picture->chooseAgain($this->outcome, CreateProgram::FORM);

        return $back;
    }

    /**
     * Where the fields or the pay are refused: back to the form, with the line that the other changes were
     * saved where an earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise with what
     * was typed; a picture chosen, where it was still to be sent, is asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $form  The program's page, which is its form.
     * @param  ?ProgramPictureInput  $picture  The picture part, where it was still to be sent; null once it was.
     */
    private function refusedLater(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $form, ?ProgramPictureInput $picture): RedirectResponse
    {
        $back = $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), CreateProgram::FORM, $form)
            ?? $this->outcome->refused($request, $refused, $operation, CreateProgram::FORM, $form);
        $picture?->chooseAgain($this->outcome, CreateProgram::FORM);

        return $back;
    }

    /**
     * The list the page was opened from, as its address carries it ({@see Stepping}), so the page a save
     * comes back to keeps its way back and its stepping: the form's address carries the page's own, as
     * Delete's does ({@see RetireProgram}).
     *
     * @param  Request  $request  The form's request.
     * @return array<string, string> The list's address and the place among a search's lines, each where given.
     */
    public static function listOf(Request $request): array
    {
        $kept = [];
        foreach ([ListUrl::FIELD, Stepping::AT] as $field) {
            $given = FormInput::query($request, $field);
            if ($given !== null && strlen($given) <= ListUrl::LENGTH) {
                $kept[$field] = $given;
            }
        }

        return $kept;
    }

    /**
     * The version tag an answer carries, or its refusal.
     *
     * @param  Program|Refusal  $result  The API's answer.
     */
    private static function tagOf(Program|Refusal $result): Refusal|string
    {
        return $result instanceof Refusal ? $result : $result->etag;
    }
}
