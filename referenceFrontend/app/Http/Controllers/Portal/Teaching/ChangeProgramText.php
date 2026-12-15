<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeProgramTextRequest;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Programs\PictureInput;
use App\Http\Controllers\Admin\Programs\ProgramPictureInput;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/teaching/programs/{programId}/text`: Save, on Edit the program ({@see ShowProgramText}). The
 * description goes first, through `changeProgramText`, and only where it was typed otherwise than the page
 * was drawn with (its field `drawn`); then the picture ({@see ProgramPictureInput}): a file chosen is set,
 * the tick removes it. A file that did not arrive, or a file with the tick, is refused before anything is
 * sent. A refusal of the description sends no picture and comes back to the page in the server's words,
 * with what was typed kept and the picture asked for again beside its field; a picture refused once the
 * description was saved draws the page again from the program as it now stands, with the server's words
 * beside the field. Saved, it lands where the page was opened from: the class's card, named by the form's
 * `eventId`, or Teaching. The description goes with the program's version tag the form was drawn with ({@see
 * RecordTags}), and the picture with the tag the description's save answered, or the form's where the
 * description was not sent.
 */
final readonly class ChangeProgramText
{
    /** The form's name on its page. */
    public const string FORM = 'programText';

    /** The field that carries what the description was drawn with. */
    public const string DRAWN = 'drawn';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The page, and where a save lands.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of the picture as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the picture chosen.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
    ) {}

    /**
     * Save it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $programId  The program, from the path.
     */
    public function __invoke(Request $request, string $programId): RedirectResponse
    {
        $sessionId = ShowProgramText::fromEvent(FormInput::filled($request, ShowProgramText::FROM_EVENT));
        $page = $this->urls->route('portal.teaching.programs.text', ['programId' => $programId, ...($sessionId === null ? [] : [ShowProgramText::FROM_EVENT => $sessionId])]);
        $landing = $sessionId === null ? $this->urls->route('portal.teaching') : $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
        $picture = ProgramPictureInput::of($request, true, $this->uploads);
        $early = $picture->refusedBeforeSending();
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'changeProgramText', self::FORM, $page);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeProgramText', self::FORM, $page);
        }
        $description = self::oneEnding(FormInput::text($request, 'description'));
        $drawn = FormInput::group($request, self::DRAWN)['description'] ?? null;
        $changed = ! is_string($drawn) || self::oneEnding($drawn) !== $description;
        if ($changed) {
            $saved = $this->api->changeProgramText($programId, new ChangeProgramTextRequest($description), $etag);
            if ($saved instanceof Refusal) {
                $back = $this->outcome->refused($request, $saved, 'changeProgramText', self::FORM, $page);
                $picture->chooseAgain($this->outcome, self::FORM);

                return $back;
            }
            $etag = $saved->etag;
        }
        $sent = $picture->sendPicture($programId, $etag, $this->api, $this->refusals);
        if ($sent instanceof ShownRefusal) {
            if ($changed) {
                $this->outcome->keep(PictureInput::OTHERS_SAVED, ['saved' => '1']);
            }

            return $this->outcome->refusedShown($request, $sent, self::FORM, $page, []);
        }

        return $this->outcome->done($request, $landing, $changed || $sent !== null ? 'Program saved' : 'Nothing changed');
    }

    /**
     * Text with each line ended the one way, as a browser may send either.
     *
     * @param  string  $text  The text as sent.
     */
    private static function oneEnding(string $text): string
    {
        return str_replace(["\r\n", "\r"], "\n", $text);
    }
}
