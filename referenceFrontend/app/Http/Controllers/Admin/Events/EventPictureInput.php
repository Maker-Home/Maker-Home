<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\ChosenFiles;
use App\Support\Admin\Events\EventWords;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Http\Request;

/**
 * The picture part of the event's form (docs/design.md EVT-42; setEventPicture, removeEventPicture): a
 * file chosen in the kit's one picture field, or, on the change form where the event has a picture, the
 * tick that removes it. It is sent after the event's own fields, and only once they are saved. The bytes go
 * to the API as they came, which reads their type from them and refuses a file that is no picture it
 * takes, or too large, in its own words; the frontend keeps nothing of it, and takes the file out of the
 * request, so it is never put back as old input. It is read by the one reader ({@see FileUploads}). A
 * file chosen that did not arrive, and a file chosen with the tick set, are refused before anything is
 * sent. A file chosen before the dialog that confirms it is you does not come with the form sent again
 * after it ({@see ChosenFiles}): it is asked for again beside its field, as a refusal of the picture is.
 */
final readonly class EventPictureInput
{
    /** The field of the picture. */
    public const string FILE_FIELD = 'picture';

    /** The tick that removes the picture. */
    public const string REMOVE_FIELD = 'removePicture';

    /**
     * The hidden field that carries the id of the picture the page drew, empty for none. The Save reads it
     * never; it is there so a picture set or removed by someone else is a field drawn otherwise, and the page
     * takes no new tag over it (public/assets/recordHead.js, `renews`).
     */
    public const string DRAWN_FIELD = 'pictureDrawn';

    /** The name under which the new event's page is told its picture was refused, and why. */
    public const string NOT_SAVED = 'eventPictureNotSaved';

    /** The name under which the change form is told its other changes were saved before its picture was refused. */
    public const string OTHERS_SAVED = 'eventPictureOthersSaved';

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
     *                           event's, whose event has no picture yet, does not, so a tick sent to it is not read.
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
        $words = $this->notArrived ?? ($this->bytes !== '' && $this->remove ? EventWords::PICTURE_OR_REMOVE : null);

        return $words === null ? null : new Refusal(new RefusalError(RefusalCode::Malformed->value, $words, 'The frontend did not send the form: its picture did not arrive, or a picture was chosen and its removal ticked.',
            [self::FILE_FIELD => $words], null, null, null, null, null, null, null, null, null, null, null, null));
    }

    /**
     * After a refusal of the event's own fields, which was kept for the form's page, say beside the
     * picture field that the file must be chosen again, where one was, or one was lost on the way through
     * the dialog.
     *
     * @param  AdminFeedback  $feedback  Where the refusal was kept.
     * @param  string  $form  The form's name on its page.
     */
    public function chooseAgain(AdminFeedback $feedback, string $form): void
    {
        $kept = $feedback->refusal();
        if (($this->bytes === '' && ! $this->lost) || $kept === null) {
            return;
        }
        $feedback->refused(new ShownRefusal($kept->code, $kept->message, [...$kept->fields, self::FILE_FIELD => EventWords::PICTURE_AGAIN], $kept->permission), $form);
    }

    /**
     * Send the picture, once the event's own fields are saved: set it where a file was chosen, remove it
     * where the tick was set, and nothing otherwise. A file lost on the way through the dialog is sent
     * nowhere, and answered as refused, asked for again beside its field.
     *
     * @param  string  $eventId  The event.
     * @param  string  $etag  The event's version tag to send with it: the one the form was drawn with, or the
     *                        one the save before it in the same press answered.
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @return ShownRefusal|string|null The refusal, in the server's words beside the picture field; what
     *                                  was done, for the person; null where nothing was sent.
     */
    public function sendPicture(string $eventId, string $etag, ApiClient $api, RefusalsForPeople $refusals): ShownRefusal|string|null
    {
        if ($this->lost) {
            return self::chosenAgain();
        }
        if ($this->bytes !== '') {
            $set = $api->setEventPicture($eventId, $this->bytes, $etag);

            return $set instanceof Refusal ? self::beside($refusals->forPerson($set, 'setEventPicture')) : 'The picture was saved.';
        }
        if ($this->remove) {
            $removed = $api->removeEventPicture($eventId, $etag);

            // A tick sent again, from a second tab or after a lost answer, finds no picture: it was removed.
            return $removed instanceof Refusal && $removed->error->code !== RefusalCode::NotFound->value ? self::beside($refusals->forPerson($removed, 'removeEventPicture')) : 'The picture was removed.';
        }

        return null;
    }

    /**
     * The words the new event's page says, in a notice that stays, where its picture was refused; null
     * where none was.
     *
     * @param  AdminFeedback  $feedback  Where they were kept.
     */
    public static function notSaved(AdminFeedback $feedback): ?string
    {
        return $feedback->kept(self::NOT_SAVED)['words'] ?? null;
    }

    /**
     * Whether the change form is drawn again after its other changes were saved and its picture refused.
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
        return new ShownRefusal(RefusalCode::Malformed->value, EventWords::PICTURE_AGAIN, [self::FILE_FIELD => EventWords::PICTURE_AGAIN]);
    }

    /**
     * A refusal of the picture, said beside its field in the server's words: the fields the server names
     * are of the file it was sent, not of the form.
     *
     * @param  ShownRefusal  $shown  The refusal as a person reads it.
     */
    private static function beside(ShownRefusal $shown): ShownRefusal
    {
        return new ShownRefusal($shown->code, $shown->message, [self::FILE_FIELD => $shown->message], $shown->permission);
    }
}
