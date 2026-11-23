<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\ChosenFiles;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Http\Request;

/**
 * One picture group of a person's Edit (docs/design.md MEM-13, MEM-18): the photo (setPersonPhoto,
 * removePersonPhoto), a file chosen in the kit's one photo field or the tick that removes the photo they
 * gave; or the private photo (setPersonPrivatePhoto), a file chosen alone, since nothing removes it. It is
 * sent after the person's other changes, the photo before the private photo, and only where a file was
 * chosen or the tick set ({@see ChangePerson}). The bytes go to the API as they came, which reads their type
 * from them and refuses a file that is no picture it takes, or too large, in its own words; the frontend keeps
 * nothing of it, and takes the file out of the request, so it is never put back as old input. It is read by
 * the one reader ({@see FileUploads}). A file chosen that did not arrive, and a file chosen with the tick set,
 * are refused before anything is sent. A file chosen before the dialog that confirms it is you does not come
 * with the form sent again after it ({@see ChosenFiles}): it is asked for again beside its field, as a refusal
 * of the file is. A group the person may not change is not read at all.
 */
final readonly class PersonPhotoInput
{
    /** The field of the photo. */
    public const string PHOTO_FIELD = 'photo';

    /** The tick that removes the photo. */
    public const string REMOVE_PHOTO_FIELD = 'removePhoto';

    /** The field of the private photo. */
    public const string PRIVATE_PHOTO_FIELD = 'privatePhoto';

    /** What the form says where a file was chosen and the photo's removal ticked. */
    public const string PHOTO_OR_REMOVE = 'Choose a new photo or remove the photo, not both.';

    /** What the form says beside the photo after a refusal of something else, since a file cannot be put back. */
    public const string PHOTO_AGAIN = 'Choose the photo again.';

    /** What the form says beside the tick where the person gave no photo to remove, their picture being their Gravatar. */
    public const string NO_UPLOAD = 'There is no uploaded photo to remove.';

    /** What the form says beside the private photo after a refusal of something else. */
    public const string PRIVATE_PHOTO_AGAIN = 'Choose the private photo again.';

    /**
     * @param  string  $field  The form's field of the file.
     * @param  string  $bytes  The file chosen, as it came; empty for none.
     * @param  bool  $remove  Whether the tick that removes the photo was set.
     * @param  ?string  $notArrived  The reader's sentence where a file was chosen and did not arrive; null otherwise.
     * @param  bool  $lost  Whether a file was chosen before the dialog that confirms it is you and did not come
     *                      with the form sent again after it ({@see ChosenFiles}).
     */
    private function __construct(
        public string $field,
        public string $bytes,
        public bool $remove,
        public ?string $notArrived,
        public bool $lost = false,
    ) {}

    /**
     * The photo group of the form, with its file taken out of the request.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $may  Whether the person may change it: where not, nothing of it is read.
     * @param  FileUploads  $uploads  The one reader of a file a form sends.
     */
    public static function photo(Request $request, bool $may, FileUploads $uploads): self
    {
        return self::read($request, self::PHOTO_FIELD, $may, $may && FormInput::text($request, self::REMOVE_PHOTO_FIELD) === '1', $uploads);
    }

    /**
     * The private photo group of the form, with its file taken out of the request.
     *
     * @param  Request  $request  The form's request.
     * @param  bool  $may  Whether the person may set it: where not, nothing of it is read.
     * @param  FileUploads  $uploads  The one reader of a file a form sends.
     */
    public static function privatePhoto(Request $request, bool $may, FileUploads $uploads): self
    {
        return self::read($request, self::PRIVATE_PHOTO_FIELD, $may, false, $uploads);
    }

    /**
     * Whether anything of the group is to be sent: a file chosen, or the tick set; or a file lost on the way
     * through the dialog, which is asked for again in its place.
     */
    public function toSend(): bool
    {
        return $this->bytes !== '' || $this->remove || $this->lost;
    }

    /**
     * The refusal of the group before anything is sent, on its field, as the API answers a malformed field, so
     * it is shown and logged the same way: a file chosen that did not arrive, in the reader's words, or a file
     * chosen with the tick set. Null where the form may be sent.
     */
    public function refusedBeforeSending(): ?Refusal
    {
        $words = $this->notArrived ?? ($this->bytes !== '' && $this->remove ? self::PHOTO_OR_REMOVE : null);

        return $words === null ? null : new Refusal(new RefusalError(RefusalCode::Malformed->value, $words, 'The frontend did not send the form: a photo did not arrive, or a photo was chosen and its removal ticked.',
            [$this->field => $words], null, null, null, null, null, null, null, null, null, null, null, null));
    }

    /**
     * After a refusal of something else, which was kept for the form's page, say beside the field that the file
     * must be chosen again, where one was, or one was lost on the way through the dialog.
     *
     * @param  AdminFeedback  $feedback  Where the refusal was kept.
     * @param  string  $form  The form's name on its page.
     */
    public function chooseAgain(AdminFeedback $feedback, string $form): void
    {
        $kept = $feedback->refusal();
        if (($this->bytes === '' && ! $this->lost) || $kept === null || isset($kept->fields[$this->field])) {
            return;
        }
        $feedback->refused(new ShownRefusal($kept->code, $kept->message, [...$kept->fields, $this->field => $this->again()], $kept->permission), $form);
    }

    /**
     * Send the group: set the file chosen, or remove the photo where the tick was set. A file lost on the way
     * through the dialog is sent nowhere, and answered as refused, asked for again beside its field.
     *
     * @param  string  $personId  The person.
     * @param  string  $etag  The person's version tag to send with it: the one the call before it answered, or
     *                        the form's where nothing was saved before it.
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @return ShownRefusal|array{words: string, etag: string}|null The refusal, in the server's words beside the
     *                                                              field, or {@see NO_UPLOAD} where the tick found no
     *                                                              photo they gave; what was done and the tag
     *                                                              answered; null where nothing was sent.
     */
    public function sendChosen(string $personId, string $etag, ApiClient $api, RefusalsForPeople $refusals): ShownRefusal|array|null
    {
        if ($this->lost) {
            return $this->beside(new ShownRefusal(RefusalCode::Malformed->value, $this->again()));
        }
        if ($this->bytes !== '' && $this->field === self::PRIVATE_PHOTO_FIELD) {
            $set = $api->setPersonPrivatePhoto($personId, $this->bytes, $etag);

            return $set instanceof Refusal ? $this->beside($refusals->forPerson($set, 'setPersonPrivatePhoto')) : ['words' => 'The private photo was saved.', 'etag' => $set->etag];
        }
        if ($this->bytes !== '') {
            $set = $api->setPersonPhoto($personId, $this->bytes, $etag);

            return $set instanceof Refusal ? $this->beside($refusals->forPerson($set, 'setPersonPhoto')) : ['words' => 'The photo was saved.', 'etag' => $set->etag];
        }
        if (! $this->remove) {
            return null;
        }
        $removed = $api->removePersonPhoto($personId, $etag);
        if (! $removed instanceof Refusal) {
            return ['words' => 'The photo was removed.', 'etag' => $removed->etag];
        }

        // No photo they gave is found where their picture is their Gravatar: said so beside the field.
        return $this->beside($removed->error->code === RefusalCode::NotFound->value ? new ShownRefusal(RefusalCode::NotFound->value, self::NO_UPLOAD) : $refusals->forPerson($removed, 'removePersonPhoto'));
    }

    /**
     * Read one group.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $field  The form's field of the file.
     * @param  bool  $may  Whether the person may change it.
     * @param  bool  $remove  Whether the tick that removes it was set.
     * @param  FileUploads  $uploads  The one reader of a file a form sends.
     */
    private static function read(Request $request, string $field, bool $may, bool $remove, FileUploads $uploads): self
    {
        $file = $request->files->get($field);
        $request->files->remove($field);
        if (! $may) {
            return new self($field, '', false, null);
        }
        $upload = $uploads->read($file, '');

        return new self($field, $upload->bytes, $remove, $upload->chosen ? $upload->fault : null, ChosenFiles::note($request, $field, $upload->chosen));
    }

    /**
     * What is said beside the field where its file is to be chosen again.
     */
    private function again(): string
    {
        return $this->field === self::PHOTO_FIELD ? self::PHOTO_AGAIN : self::PRIVATE_PHOTO_AGAIN;
    }

    /**
     * A refusal of the file, said beside its field in the server's words: the fields the server names are of
     * the file it was sent, not of the form.
     *
     * @param  ShownRefusal  $shown  The refusal as a person reads it.
     */
    private function beside(ShownRefusal $shown): ShownRefusal
    {
        return new ShownRefusal($shown->code, $shown->message, [$this->field => $shown->message], $shown->permission);
    }
}
