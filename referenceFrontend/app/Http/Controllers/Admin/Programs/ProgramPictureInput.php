<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Http\Request;

/**
 * The picture part of a program's forms (setProgramPicture, removeProgramPicture): the admin's new program
 * and Edit the program, and the member's side page where a program's instructors change its description and
 * picture. It is read as a session's picture field is, by the same fields and the same reader
 * ({@see PictureInput}): a file chosen in the kit's one picture field, or, where the program has a
 * picture, the tick that removes it. It is sent after the program's own fields, and only once they are
 * saved. The bytes go to the API as they came, which reads their type from them and refuses a file that is
 * no picture it takes, or too large, in its own words; the frontend keeps nothing of it.
 */
final readonly class ProgramPictureInput
{
    /** The name under which the program's page is told the new program's picture was refused, and why. */
    public const string NOT_SAVED = 'programPictureNotSaved';

    /**
     * @param  PictureInput  $picture  The picture part as the form sent it.
     */
    private function __construct(private PictureInput $picture) {}

    /**
     * The picture part of the form, with the file taken out of the request.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $removable  Whether the form offers the tick: a program's change forms do, and the new
     *                           program's, which has no picture yet, does not, so a tick sent to it is not read.
     * @param  FileUploads  $uploads  The one reader of a file a form sends.
     */
    public static function of(Request $request, bool $removable, FileUploads $uploads): self
    {
        return new self(PictureInput::of($request, $removable, $uploads));
    }

    /**
     * Whether anything of the picture is to be sent: a file chosen, or the tick set.
     */
    public function toSend(): bool
    {
        return $this->picture->toSend();
    }

    /**
     * The refusal of the picture part before anything is sent: a file chosen that did not arrive, or a file
     * chosen with the tick set. Null where the form may be sent.
     */
    public function refusedBeforeSending(): ?Refusal
    {
        return $this->picture->refusedBeforeSending();
    }

    /**
     * After a refusal of the program's own fields, say beside the picture field that the file must be
     * chosen again, where one was.
     *
     * @param  FormOutcome  $outcome  Where the refusal was kept.
     * @param  string  $form  The form's name on its page.
     */
    public function chooseAgain(FormOutcome $outcome, string $form): void
    {
        $this->picture->chooseAgain($outcome, $form);
    }

    /**
     * Send the picture, once the program's own fields are saved: set it where a file was chosen, remove it
     * where the tick was set, and nothing otherwise.
     *
     * @param  string  $programId  The program.
     * @param  string  $etag  The program's version tag to send with it: the one the form was drawn with, or the
     *                        one the save before it in the same press answered.
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @return ShownRefusal|string|null The refusal, in the server's words beside the picture field; what
     *                                  was done, for the person; null where nothing was sent.
     */
    public function sendPicture(string $programId, string $etag, ApiClient $api, RefusalsForPeople $refusals): ShownRefusal|string|null
    {
        $sent = $this->sendTagged($programId, $etag, $api, $refusals);

        return is_array($sent) ? $sent['words'] : $sent;
    }

    /**
     * Send the picture as {@see sendPicture()} does, and say the program's version tag its answer carries,
     * for a call of the same save that comes after it.
     *
     * @param  string  $programId  The program.
     * @param  string  $etag  The program's version tag to send with it.
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @return ShownRefusal|array{words: string, etag: string}|null The refusal, beside the picture field;
     *                                                              what was done and the tag answered (the
     *                                                              one sent, where a tick sent again found
     *                                                              no picture); null where nothing was sent.
     */
    public function sendTagged(string $programId, string $etag, ApiClient $api, RefusalsForPeople $refusals): ShownRefusal|array|null
    {
        if ($this->picture->lost) {
            return PictureInput::chosenAgain();
        }
        if ($this->picture->bytes !== '') {
            $set = $api->setProgramPicture($programId, $this->picture->bytes, $etag);

            return $set instanceof Refusal ? self::beside($refusals->forPerson($set, 'setProgramPicture')) : ['words' => 'The picture was saved.', 'etag' => $set->etag];
        }
        if ($this->picture->remove) {
            $removed = $api->removeProgramPicture($programId, $etag);
            if (! $removed instanceof Refusal) {
                return ['words' => 'The picture was removed.', 'etag' => $removed->etag];
            }

            // A tick sent again, from a second tab or after a lost answer, finds no picture: it was removed.
            return $removed->error->code !== RefusalCode::NotFound->value ? self::beside($refusals->forPerson($removed, 'removeProgramPicture')) : ['words' => 'The picture was removed.', 'etag' => $etag];
        }

        return null;
    }

    /**
     * The words the program's page says, in a notice that stays, where the new program's picture was
     * refused; null where none was.
     *
     * @param  AdminFeedback  $feedback  Where they were kept.
     */
    public static function notSaved(AdminFeedback $feedback): ?string
    {
        return $feedback->kept(self::NOT_SAVED)['words'] ?? null;
    }

    /**
     * The words of that notice.
     *
     * @param  string  $words  The server's words for the picture refused.
     */
    public static function notSavedWords(string $words): string
    {
        return 'The program was created. Its picture was not saved: '.rtrim($words).' Add it on this page.';
    }

    /**
     * A refusal of the picture, said beside its field in the server's words.
     *
     * @param  ShownRefusal  $shown  The refusal as a person reads it.
     */
    private static function beside(ShownRefusal $shown): ShownRefusal
    {
        return new ShownRefusal($shown->code, $shown->message, [PictureInput::FILE_FIELD => $shown->message], $shown->permission);
    }
}
