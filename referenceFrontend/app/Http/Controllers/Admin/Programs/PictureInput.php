<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Programs;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\ChosenFiles;
use App\Support\Admin\FormInput;
use App\Support\Admin\Sessions\SessionWords;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Http\Request;

/**
 * The picture field of a program's form, and of the new program the New session page makes (docs/design.md
 * EVT-1; setProgramPicture, removeProgramPicture), as {@see ProgramPictureInput} sends it: a file chosen in
 * the kit's one picture field, or, on the change form where the program has a picture, the tick that
 * removes it. It is sent after the program's own fields, and only once they are saved. The bytes go
 * to the API as they came, which reads their type from them and refuses a file that is no picture it
 * takes, or too large, in its own words; the frontend keeps nothing of it, and takes the file out of the
 * request, so it is never put back as old input. It is read by the one reader ({@see FileUploads}). A
 * file chosen that did not arrive, and a file chosen with the tick set, are refused before anything is
 * sent. A file chosen before the dialog that confirms it is you does not come with the form sent again
 * after it ({@see ChosenFiles}): it is asked for again beside its field, as a refusal of the picture is.
 */
final readonly class PictureInput
{
    /** The field of the picture. */
    public const string FILE_FIELD = 'picture';

    /** The name under which a form is told its other changes were saved before its picture was refused. */
    public const string OTHERS_SAVED = 'pictureOthersSaved';

    /** The tick that removes the picture. */
    public const string REMOVE_FIELD = 'removePicture';

    /**
     * The hidden field that carries the id of the picture the page drew, empty for none. The Save reads it
     * never; it is there so a picture set or removed by someone else is a field drawn otherwise, and the page
     * takes no new tag over it (public/assets/recordHead.js, `renews`).
     */
    public const string DRAWN_FIELD = 'pictureDrawn';

    /**
     * @param  string  $bytes  The file chosen, as it came; empty for none.
     * @param  bool  $remove  Whether the tick that removes the picture was set.
     * @param  ?string  $notArrived  The reader's sentence where a file was chosen and did not arrive; null otherwise.
     * @param  bool  $lost  Whether a file was chosen before the dialog that confirms it is you and did not come
     *                      with the form sent again after it.
     */
    private function __construct(
        public string $bytes,
        public bool $remove,
        public ?string $notArrived,
        public bool $lost = false,
    ) {}

    /**
     * The picture part of the form, with the file taken out of the request.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $removable  Whether the form offers the tick: the change form's does, and the new
     *                           session's, whose session has no picture yet, does not, so a tick sent to it is not read.
     * @param  FileUploads  $uploads  The one reader of a file a form sends.
     */
    public static function of(Request $request, bool $removable, FileUploads $uploads): self
    {
        $upload = $uploads->read($request->files->get(self::FILE_FIELD), '');
        $request->files->remove(self::FILE_FIELD);

        return new self($upload->bytes, $removable && FormInput::text($request, self::REMOVE_FIELD) === '1', $upload->chosen ? $upload->fault : null,
            ChosenFiles::note($request, self::FILE_FIELD, $upload->chosen));
    }

    /**
     * Whether anything of the picture is to be sent: a file chosen, or the tick set; or a file lost on the
     * way through the dialog, which is asked for again in its place.
     */
    public function toSend(): bool
    {
        return $this->bytes !== '' || $this->remove || $this->lost;
    }

    /**
     * The refusal of the picture part before anything is sent, on the picture field, as the API answers a
     * malformed field, so it is shown and logged the same way: a file chosen that did not arrive, in the
     * reader's words, or a file chosen with the tick set. Null where the form may be sent.
     */
    public function refusedBeforeSending(): ?Refusal
    {
        $words = $this->notArrived ?? ($this->bytes !== '' && $this->remove ? SessionWords::PICTURE_OR_REMOVE : null);

        return $words === null ? null : new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, $words, 'The frontend did not send the form: its picture did not arrive, or a picture was chosen and its removal ticked.',
            [self::FILE_FIELD => $words], null, null, null, null, null, null, null, null, null, null, null, null));
    }

    /**
     * After a refusal of the session's own fields, which was kept for the form's page, say beside the
     * picture field that the file must be chosen again, where one was, or one was lost on the way through
     * the dialog.
     *
     * @param  FormOutcome  $outcome  Where the refusal was kept.
     * @param  string  $form  The form's name on its page.
     */
    public function chooseAgain(FormOutcome $outcome, string $form): void
    {
        if ($this->bytes !== '' || $this->lost) {
            $outcome->alsoAtField($form, self::FILE_FIELD, SessionWords::PICTURE_AGAIN);
        }
    }

    /**
     * Whether the form is drawn again after its other changes were saved and its picture refused.
     *
     * @param  AdminFeedback  $feedback  Where it was kept.
     */
    public static function othersSaved(AdminFeedback $feedback): bool
    {
        return $feedback->kept(self::OTHERS_SAVED) !== null;
    }

    /**
     * Whether a refusal of the form is of the picture alone, so its words are said beside the field and
     * not above the form: a refusal of the picture, and of a file chosen with the tick set, says beside the
     * field what it says, where a refusal of the other fields only asks for the file again there.
     *
     * @param  ?ShownRefusal  $refusal  The form's refusal; null for none.
     */
    public static function isOfThePicture(?ShownRefusal $refusal): bool
    {
        return $refusal !== null && ($refusal->fields[self::FILE_FIELD] ?? null) === $refusal->message;
    }

    /**
     * The picture lost on the way through the dialog, answered as a refusal of it, beside its field.
     */
    public static function chosenAgain(): ShownRefusal
    {
        return new ShownRefusal(RefusalCode::InvalidArgument->value, SessionWords::PICTURE_AGAIN, [self::FILE_FIELD => SessionWords::PICTURE_AGAIN]);
    }
}
