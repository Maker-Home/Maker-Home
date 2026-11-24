<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetPersonProfileFieldsRequest;
use App\ApiClient\SetPersonProfileFieldsRequestValues;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProfileFieldInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use App\Support\Portal\ChoicesRefusals;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/profile`: change one's own details, the values of the fields the organization defines
 * for itself and the photo with the form's one Save (docs/design.md POR-9, MEM-13). The contact details,
 * the emergency contact and Use my Gravatar go first, as one change (`changePerson`), each part as the form
 * holds it, a part left empty as none; the email of a person who signs in is not among them, since its
 * change and a separate address for messages each save apart ({@see ShowProfile}). Once they are saved, More about you, where the form drew any of
 * its fields: every value it held, each by its field's key in its type's form
 * ({@see ProfileFieldInput::fromForm()}), an empty one cleared (`setPersonProfileFields`), all set or none. Then the photo: a file chosen is kept as the person's photo
 * (`setPersonPhoto`), its bytes as they came, which the API reads the type of and refuses where it is no
 * picture it takes, or too large; or, where Remove my photo was ticked and no file chosen, the photo is
 * removed (`removePersonPhoto`). A file chosen with the tick set is kept: the new photo wins. The first
 * call goes with the version tag of the record the form was drawn with, and each call after it with the
 * one the call before it answered ({@see RecordTags}).
 *
 * A refusal of the change goes back to the form's own page ({@see ShowProfileForm}) in the API's words, with
 * what was typed, each field at fault marked, and nothing after it sent; a file that did not arrive is
 * refused before anything is sent. Where the details were saved and a later call was then refused, the
 * first refusal stops the rest, and the form is drawn again saying what was saved and what was not
 * ({@see NOT_SAVED}), with the refusal in the server's words beside what it refused: a refusal of the
 * fields above their group, each field it names marked, and what was typed put back; a refusal of the
 * photo beside the photo, with the details as saved. A change saved goes to the profile, which says so.
 * The frontend keeps nothing of the file, and takes it out of the request, so it is never put back as old
 * input.
 */
final readonly class UpdateProfile
{
    /** The form's name on the profile page. */
    public const string FORM = 'details';

    /** The field of the picture chosen. */
    public const string PHOTO_FIELD = 'photo';

    /** The tick that removes the person's photo. */
    public const string REMOVE_FIELD = 'removePhoto';

    /** The group of the values of the fields the organization defines, each under its field's key. */
    public const string VALUES_FIELD = 'values';

    /** The name of More about you, as the form names its group and says it was not saved. */
    public const string MORE_ABOUT_YOU = 'More about you';

    /** The name under which the form is told, in `words`, that the details were saved and what then was not. */
    public const string NOT_SAVED = 'profileNotSaved';

    /** What the form says beside the photo after a refusal of the details, since a file cannot be put back. */
    public const string PHOTO_AGAIN = 'Choose the photo again.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose details they are.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The profile page and the form's own page.
     * @param  FileUploads  $uploads  The picture, as it arrived.
     * @param  RefusalsForPeople  $refusals  A refusal of the photo, as a person reads it.
     * @param  AdminFeedback  $feedback  What the form says when the photo alone was refused.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private FileUploads $uploads,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.profile.edit');
        $upload = $this->uploads->read($request->files->get(self::PHOTO_FIELD), '');
        $request->files->remove(self::PHOTO_FIELD);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        if ($upload->chosen && $upload->fault !== null) {
            return $this->outcome->refused($request, ChoicesRefusals::noPhoto($upload->fault), 'setPersonPhoto', self::FORM, $backTo);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $backTo);
        }
        $changed = $this->api->changePerson($token->personId, (new DetailsInput($request))->change(), $etag);
        if ($changed instanceof Refusal) {
            $back = $this->outcome->refused($request, $changed, 'changePerson', self::FORM, $backTo);
            $this->chooseAgain($upload->bytes);

            return $back;
        }
        $etag = $changed->etag;
        $remove = FormInput::ticked($request, self::REMOVE_FIELD);
        $values = self::values($request);
        if ($values !== []) {
            $set = $this->api->setPersonProfileFields($token->personId, new SetPersonProfileFieldsRequest($values), $etag);
            if ($set instanceof Refusal) {
                $this->feedback->refused($this->aboveTheFields($this->refusals->forPerson($set, 'setPersonProfileFields'), $values, $upload->bytes), self::FORM);
                $this->feedback->keep(self::NOT_SAVED, ['words' => self::notSaved($upload->bytes !== '' || $remove ? [self::MORE_ABOUT_YOU, 'your photo'] : [self::MORE_ABOUT_YOU])]);
                // What was typed is put back, but not the tag: the details were saved, and the form is drawn with the tag they left.
                $request->flashExcept(['_token', RecordTags::FIELD]);

                return new RedirectResponse($backTo, 303);
            }
            $etag = $set->etag;
        }
        $photo = $this->sendPhoto($token->personId, $upload->bytes, $remove, $etag);
        if ($photo instanceof ShownRefusal) {
            $this->feedback->refused($photo, self::FORM);
            $this->feedback->keep(self::NOT_SAVED, ['words' => self::notSaved(['your photo'])]);

            return new RedirectResponse($backTo, 303);
        }

        return $this->outcome->done($request, $this->urls->route('portal.profile'), 'Your details were saved.');
    }

    /**
     * The values of the fields the organization defines that the form held, each by its field's key in its
     * type's form; an empty one clears its value. None where the form drew none of them.
     *
     * @param  Request  $request  The form.
     * @return list<SetPersonProfileFieldsRequestValues>
     */
    private static function values(Request $request): array
    {
        $values = [];
        foreach (FormInput::group($request, self::VALUES_FIELD) as $key => $sent) {
            if (is_array($sent)) {
                $values[] = new SetPersonProfileFieldsRequestValues((string) $key, ProfileFieldInput::fromForm($sent));
            }
        }

        return $values;
    }

    /**
     * What the form says when the details were saved and a part after them was not.
     *
     * @param  non-empty-list<string>  $parts  What was not saved, in the order it would have been sent.
     */
    private static function notSaved(array $parts): string
    {
        return 'Your details were saved. '.ucfirst(implode(' and ', $parts)).(count($parts) === 1 ? ' was' : ' were').' not saved.';
    }

    /**
     * A refusal of the fields the organization defines, said above their group in the server's words, each
     * field it finds at fault, which it names by its place in what was sent (`values.0.value`), marked on its
     * own input (`values.{key}`); and, where a file was chosen, which was not sent, that it must be chosen
     * again.
     *
     * @param  ShownRefusal  $shown  The refusal as a person reads it.
     * @param  list<SetPersonProfileFieldsRequestValues>  $values  The values sent, in the order sent.
     * @param  string  $bytes  The file chosen, as it came; empty for none.
     */
    private function aboveTheFields(ShownRefusal $shown, array $values, string $bytes): ShownRefusal
    {
        $fields = [self::VALUES_FIELD => $shown->message];
        foreach ($shown->fields as $name => $message) {
            $place = preg_match('/^values\.(\d+)(\.|$)/', (string) $name, $found) === 1 ? (int) $found[1] : null;
            $key = $place !== null ? ($values[$place] ?? null)?->fieldKey : null;
            if ($key !== null) {
                $fields[self::VALUES_FIELD.'.'.$key] = $message;
            }
        }
        if ($bytes !== '') {
            $fields[self::PHOTO_FIELD] = self::PHOTO_AGAIN;
        }

        return new ShownRefusal($shown->code, $shown->message, $fields, $shown->permission);
    }

    /**
     * Send the photo, once the details are saved: keep the file chosen, or remove the photo where the tick
     * was set and no file chosen, and nothing otherwise.
     *
     * @param  string  $personId  The person.
     * @param  string  $bytes  The file chosen, as it came; empty for none.
     * @param  bool  $remove  Whether Remove my photo was ticked.
     * @param  string  $etag  The version tag the change answered, which goes with the call.
     * @return ?ShownRefusal The refusal, in the server's words beside the photo; null where it was done or nothing was sent.
     */
    private function sendPhoto(string $personId, string $bytes, bool $remove, string $etag): ?ShownRefusal
    {
        if ($bytes !== '') {
            $kept = $this->api->setPersonPhoto($personId, $bytes, $etag);

            return $kept instanceof Refusal ? $this->beside($this->refusals->forPerson($kept, 'setPersonPhoto')) : null;
        }
        if (! $remove) {
            return null;
        }
        $removed = $this->api->removePersonPhoto($personId, $etag);

        // No photo they gave is found where their picture is their Gravatar, whose own tick is beside it, or where a
        // tick sent again, from a second tab or after a lost answer, finds it already removed: either way it is done.
        return $removed instanceof Refusal && $removed->error->code !== RefusalCode::NotFound->value
            ? $this->beside($this->refusals->forPerson($removed, 'removePersonPhoto'))
            : null;
    }

    /**
     * After a refusal of the details, which was kept for the form's page, say beside the photo that the
     * file must be chosen again, where one was.
     *
     * @param  string  $bytes  The file chosen, as it came; empty for none.
     */
    private function chooseAgain(string $bytes): void
    {
        $kept = $this->feedback->refusal();
        if ($bytes === '' || $kept === null) {
            return;
        }
        $this->feedback->refused(new ShownRefusal($kept->code, $kept->message, [...$kept->fields, self::PHOTO_FIELD => self::PHOTO_AGAIN], $kept->permission), self::FORM);
    }

    /**
     * A refusal of the photo, said beside its field in the server's words: the fields the server names
     * are of the file it was sent, not of the form.
     *
     * @param  ShownRefusal  $shown  The refusal as a person reads it.
     */
    private function beside(ShownRefusal $shown): ShownRefusal
    {
        return new ShownRefusal($shown->code, $shown->message, [self::PHOTO_FIELD => $shown->message], $shown->permission);
    }
}
