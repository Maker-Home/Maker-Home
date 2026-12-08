<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangePersonDateOfBirthRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Person;
use App\ApiClient\PersonNote;
use App\ApiClient\Refusal;
use App\ApiClient\Relationship;
use App\ApiClient\SetPersonLegalNameRequest;
use App\ApiClient\SetPersonNoteRequest;
use App\ApiClient\SetPersonProfileFieldsRequest;
use App\ApiClient\SetPersonProfileFieldsRequestValues;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Relationships;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /admin/people/{personId}`: the Save of the person's page, which is their form: the fields of its
 * Details section ({@see PersonDetailsReader}; docs/design.md ADM-2, MEM-1, MEM-13, MEM-18, AGE-1). None of its calls asks a reauthentication. It sends, in this order, each only where its
 * fields were typed otherwise than the form was drawn with, or a file was chosen: setPersonLegalName, with the
 * reason where one was typed (asked where an ID check accepted the legal name, MEM-13),
 * changePersonDateOfBirth (a date left empty is sent as none on record), and changePerson with the display
 * name and the parts of the contact details that changed ({@see PersonInput::detailsChange()}). Then
 * setPersonProfileFields with every value of the fields the organization defines that changed, an emptied one
 * as none ({@see PersonInput::profileFieldsChange()}); a field it finds at fault, which it names by its place
 * in what was sent, is marked on its own input. A field the form did not send, one drawn disabled because the
 * import source is in charge of it (MIG-25) or one the caller may not change, is left out. Last the files
 * ({@see PersonPhotoInput}): the photo, set from the file chosen or removed by its tick, for a caller who may
 * change the person's details, then the private photo, set from the file chosen, for a caller who may set it.
 * A group the caller may not change is drawn disabled, so nothing of it arrives; a photo, its removal or a
 * private photo posted anyway by a caller known not to be allowed it is answered as its disabled control would
 * be, and nothing is sent ({@see FormOutcome::notPermitted()}). A file that did not arrive, and a photo chosen with its removal ticked, are refused before anything
 * is sent. Last of all the note admins keep on the person (setPersonNote, ADM-2), where it was typed otherwise
 * than drawn: emptied, it is sent as none. The note is a record of its own, so it goes with its own version tag
 * as the form was drawn with it ({@see PersonDetailsReader::NOTE_TAG}), never the person's, and coming last no
 * call after it takes the tag it answers.
 *
 * The calls go as {@see SeveralCallSave} says: the first with the person's version tag the form was drawn
 * with ({@see RecordTags}), so a person changed since the form was opened is refused in the server's words
 * and nothing is saved, and each after it with the tag the call before it answered. A refusal with nothing
 * saved yet goes back to the page with the server's words and what was typed, a file chosen asked for again.
 * A refusal after an earlier call saved goes back with the refusal at its field and, above it, that the other
 * changes were saved, or that some were and the rest is to be sent again where a call or a file was still to
 * come: with what was typed where a call of the fields was refused, and drawn from the person as
 * they now stand where a file was refused. Saved, it goes to the person's page; every way back keeps the list the
 * page was opened from, so its head keeps its stepping.
 */
final readonly class ChangePerson
{
    /** The form's name on its page. */
    public const string FORM = 'details';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  UrlGenerator  $urls  The person's page, which is the form.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call as a person reads it.
     * @param  FileUploads  $uploads  The one reader of the files chosen.
     * @param  CurrentPerson  $access  Whether the person may change the photo, and set the private photo.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private RefusalsForPeople $refusals,
        private FileUploads $uploads,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $form = $this->urls->route(ShowPerson::ROUTE, ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]);
        $maySetPhoto = $this->maySetPhoto($request, $personId);
        $maySetPrivatePhoto = ! $this->access->knownNotPermitted('setPersonPrivatePhoto');
        if (($maySetPhoto === false && self::photoSent($request)) || (! $maySetPrivatePhoto && $request->files->has(PersonPhotoInput::PRIVATE_PHOTO_FIELD))) {
            return $this->outcome->notPermitted($request, self::FORM, $form);
        }
        $photos = [
            PersonPhotoInput::photo($request, $maySetPhoto !== false, $this->uploads),
            PersonPhotoInput::privatePhoto($request, $maySetPrivatePhoto, $this->uploads),
        ];
        foreach ($photos as $photo) {
            $early = $photo->refusedBeforeSending();
            if ($early !== null) {
                return $this->backWithFiles($this->outcome->refused($request, $early, 'changePerson', self::FORM, $form), $photos);
            }
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $form);
        }
        $input = new PersonInput($request);
        $reason = $input->text('reason');
        $name = $input->changed('legalName') ? new SetPersonLegalNameRequest($input->text('legalName'), trim($reason) === '' ? Omitted::Field : $reason) : null;
        $birth = $input->changed('dateOfBirth') ? new ChangePersonDateOfBirthRequest($input->textOrNone('dateOfBirth')) : null;
        $change = $input->detailsChange();
        $values = $input->profileFieldsChange();
        $note = self::noteChange($request, $input);
        $calls = count(array_filter([$name, $birth, $change, $note], static fn (?object $body): bool => $body !== null)) + ($values === [] ? 0 : 1);
        $save = new SeveralCallSave($etag, $calls, count(array_filter($photos, static fn (PersonPhotoInput $photo): bool => $photo->toSend())));
        if ($name !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setPersonLegalName($personId, $name, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'setPersonLegalName', $form, $photos);
            }
        }
        if ($birth !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changePersonDateOfBirth($personId, $birth, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'changePersonDateOfBirth', $form, $photos);
            }
        }
        if ($change !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changePerson($personId, $change, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'changePerson', $form, $photos);
            }
        }
        if ($values !== []) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setPersonProfileFields($personId, new SetPersonProfileFieldsRequest($values), $tag), $values));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'setPersonProfileFields', $form, $photos);
            }
        }
        $done = [];
        foreach ($photos as $place => $photo) {
            $sent = $photo->sendChosen($personId, $save->etag(), $this->api, $this->refusals);
            if ($sent instanceof ShownRefusal) {
                $back = $save->fileRefusedAfterSaving($request, $this->outcome, $sent, self::FORM, $form)
                    ?? $this->outcome->refusedShown($request, $sent, self::FORM, $form);

                return $this->backWithFiles($back, array_slice($photos, $place + 1));
            }
            if ($sent !== null) {
                $save->fileSaved($sent['etag']);
                $done[] = $sent['words'];
            }
        }
        if ($note !== null) {
            $noteTag = RecordTags::sent($request, field: PersonDetailsReader::NOTE_TAG);
            if ($noteTag === null) {
                return $this->outcome->untagged($request, 'setPersonNote', self::FORM, $form);
            }
            $refused = $save->madeOutside(self::noteTagOf($this->api->setPersonNote($personId, $note, $noteTag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $refused, 'setPersonNote', $form, []);
            }
        }

        return $this->outcome->done($request, $this->pages->person($personId, OpenedFrom::keptOrSent($request)), $calls > 0 || $done !== [] ? 'Person saved' : 'Nothing changed');
    }

    /**
     * Whether the caller may set the person's photo: by the permission, or, where a photo was sent or its
     * removal ticked, as the person themselves or their guardian, as the person's record says, which is
     * read only then ({@see CurrentPerson::knownNotPermitted()}). The group is drawn disabled for anyone
     * else, so a browser sends none of it; one that arrives anyway is answered as its disabled control would
     * be, before anything is sent.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $personId  The person's id.
     * @return ?bool True where they may; false where they are known not to be allowed it and a photo or its
     *               removal was sent; null where nothing was sent, or where nothing is known, the token
     *               unread or the person's record not given, and the server answers what is sent.
     */
    private function maySetPhoto(Request $request, string $personId): ?bool
    {
        if ($this->access->mayCall('setPersonPhoto')) {
            return true;
        }
        if (! self::photoSent($request)) {
            return null;
        }
        if ($this->access->id() === $personId) {
            return ! $this->access->knownNotPermitted('setPersonPhoto', [Relationship::Own]);
        }
        $person = $this->api->readPerson($personId);

        return $person instanceof Person ? ! $this->access->knownNotPermitted('setPersonPhoto', Relationships::toPerson($person, $this->access)) : null;
    }

    /**
     * Whether the form sent a photo or its removal ticked.
     *
     * @param  Request  $request  The form's request.
     */
    private static function photoSent(Request $request): bool
    {
        return $request->files->has(PersonPhotoInput::PHOTO_FIELD) || $request->input(PersonPhotoInput::REMOVE_PHOTO_FIELD) === '1';
    }

    /**
     * Where a call of the fields is refused: back to the form, with the line of what was saved where an
     * earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise as any refusal; in both
     * with what was typed, and each file chosen asked for again.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  Refusal  $refused  The refusal, its fields named as the form names them.
     * @param  string  $operation  The operation refused.
     * @param  string  $form  The form's page.
     * @param  list<PersonPhotoInput>  $photos  The picture groups, none sent yet.
     */
    private function refusedLater(Request $request, SeveralCallSave $save, Refusal $refused, string $operation, string $form, array $photos): RedirectResponse
    {
        $back = $save->refusedAfterSaving($request, $this->outcome, $this->refusals->forPerson($refused, $operation), self::FORM, $form)
            ?? $this->outcome->refused($request, $refused, $operation, self::FORM, $form);

        return $this->backWithFiles($back, $photos);
    }

    /**
     * The way back to the form after a refusal, each file chosen that was not sent asked for again beside its field.
     *
     * @param  RedirectResponse  $back  The way back.
     * @param  list<PersonPhotoInput>  $photos  The picture groups still to be sent.
     */
    private function backWithFiles(RedirectResponse $back, array $photos): RedirectResponse
    {
        foreach ($photos as $photo) {
            $photo->chooseAgain($this->outcome, self::FORM);
        }

        return $back;
    }

    /**
     * The version tag an answer carries, or its refusal, the values of the fields the organization defines at
     * fault named as the form names them where they were sent.
     *
     * @param  Person|Refusal  $answer  The API's answer.
     * @param  list<SetPersonProfileFieldsRequestValues>  $values  The values sent, in the order sent; empty for another call.
     */
    private static function tagOf(Person|Refusal $answer, array $values = []): Refusal|string
    {
        if ($answer instanceof Refusal) {
            return $values === [] ? $answer : self::byField($answer, $values);
        }

        return $answer->etag;
    }

    /**
     * The note to send, where the form sent it typed otherwise than drawn, its ends of line as line feeds, since
     * a browser sends a box's as a carriage return and a line feed: blank, as none. Null where it was not sent
     * or is as drawn.
     *
     * @param  Request  $request  The form's request.
     * @param  PersonInput  $input  What was typed.
     */
    private static function noteChange(Request $request, PersonInput $input): ?SetPersonNoteRequest
    {
        if (! array_key_exists(PersonDetailsReader::NOTE, $request->request->all())) {
            return null;
        }
        $lines = static fn (string $text): string => str_replace(["\r\n", "\r"], "\n", $text);
        $typed = $lines($input->text(PersonDetailsReader::NOTE));
        if ($typed === $lines($input->text(PersonInput::DRAWN.'.'.PersonDetailsReader::NOTE))) {
            return null;
        }

        return new SetPersonNoteRequest(trim($typed) === '' ? null : $typed);
    }

    /**
     * The note's version tag its answer carries, or its refusal.
     *
     * @param  PersonNote|Refusal  $answer  The API's answer.
     */
    private static function noteTagOf(PersonNote|Refusal $answer): Refusal|string
    {
        return $answer instanceof Refusal ? $answer : $answer->etag;
    }

    /**
     * The refusal of the values of the fields the organization defines, each field at fault named as the
     * form names its input (`profileFields.{key}`) in place of its place in what was sent
     * (`values.0.value`), so it is marked on its own input.
     *
     * @param  Refusal  $refusal  The API's refusal.
     * @param  list<SetPersonProfileFieldsRequestValues>  $values  The values sent, in the order sent.
     */
    private static function byField(Refusal $refusal, array $values): Refusal
    {
        if ($refusal->error->fields === []) {
            return $refusal;
        }
        $fields = [];
        foreach ($refusal->error->fields as $name => $message) {
            $place = preg_match('/^values\.(\d+)(\.|$)/', (string) $name, $found) === 1 ? (int) $found[1] : null;
            $key = $place !== null ? ($values[$place] ?? null)?->fieldKey : null;
            $fields[$key !== null ? PersonInput::PROFILE_FIELDS.'.'.$key : (string) $name] = $message;
        }
        $answer = $refusal->toArray();
        $error = is_array($answer['error'] ?? null) ? $answer['error'] : [];
        $error['fields'] = $fields;

        return Refusal::fromArray([...$answer, 'error' => $error]);
    }
}
