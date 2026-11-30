<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetPersonProfileFieldsRequest;
use App\ApiClient\SetPersonProfileFieldsRequestValues;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\ProfileFieldInput;
use App\Support\Admin\RecordTags;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use App\Support\Portal\ChoicesRefusals;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/profile`: the Save of one's own profile, which is its form (docs/design.md POR-9, MEM-13):
 * the details, the values of the fields the organization defines for itself and the photo. It is sent to the
 * profile's own address, which the page draws again. The contact details, the emergency contact and Use my
 * Gravatar go first, as one change (`changePerson`), each part as the form holds it, a part left empty as
 * none, where anything of them was typed otherwise than the page was drawn with ({@see DetailsInput}); the
 * email of a person who signs in is not among them, since its change and a separate address for messages each
 * save apart, on the card Email. Then More about you, where the form drew any of its fields and one was typed
 * otherwise than drawn: every value it held, each by its field's key in its type's form
 * ({@see ProfileFieldInput::fromForm()}), an empty one cleared (`setPersonProfileFields`), all set or none.
 * Then the photo: a file chosen is kept as the person's photo (`setPersonPhoto`), its bytes as they came, which
 * the API reads the type of and refuses where it is no picture it takes, or too large; or, where Remove my
 * photo was ticked and no file chosen, the photo is removed (`removePersonPhoto`). A file chosen with the tick
 * set is kept: the new photo wins. A form sent with nothing changed makes no call and says so. The form never
 * offers the date of birth, which is given once by its own form ({@see SetDateOfBirth}), nor the private
 * photo, which the person only sees: nothing of either is read from what is sent.
 *
 * The calls go as {@see SeveralCallSave} says: the first with the version tag the page was drawn with
 * ({@see RecordTags}), each after it with the one the call before it answered. A refusal with nothing saved
 * yet goes back to the profile in the API's words, with what was typed, each field at fault marked, and
 * nothing after it sent; a file that did not arrive is refused before anything is sent. A refusal after an
 * earlier call saved goes back with the refusal beside what it refused and, above the form, that the other
 * changes were saved, or that some were and the rest is to be sent again: a refusal of the fields above their
 * group, each field it names marked, with what was typed; a refusal of the photo beside the photo, with the
 * rest drawn as saved. A file chosen and not sent is asked for again beside its field. A change saved goes
 * to the profile, which says so. The frontend keeps nothing of the file, and takes it out of the request, so
 * it is never put back as old input.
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

    /** The name of More about you, as the form names its card. */
    public const string MORE_ABOUT_YOU = 'More about you';

    /** What the form says beside the photo after a refusal of something else, since a file cannot be put back. */
    public const string PHOTO_AGAIN = 'Choose the photo again.';

    /** What the profile says where the form was sent with nothing changed. */
    public const string NOTHING = 'Nothing was changed.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose details they are.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The profile page, which is the form.
     * @param  FileUploads  $uploads  The picture, as it arrived.
     * @param  RefusalsForPeople  $refusals  A refusal of a later call, as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private FileUploads $uploads,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $profile = $this->urls->route('portal.profile');
        $upload = $this->uploads->read($request->files->get(self::PHOTO_FIELD), '');
        $request->files->remove(self::PHOTO_FIELD);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $profile);
        }
        if ($upload->chosen && $upload->fault !== null) {
            return $this->outcome->refused($request, ChoicesRefusals::noPhoto($upload->fault), 'setPersonPhoto', self::FORM, $profile);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changePerson', self::FORM, $profile);
        }
        $change = (new DetailsInput($request, true))->change();
        $values = self::changedValues($request);
        $remove = FormInput::ticked($request, self::REMOVE_FIELD);
        $photo = $upload->bytes !== '' || $remove;
        $calls = ($change === null ? 0 : 1) + ($values === [] ? 0 : 1);
        if ($calls === 0 && ! $photo) {
            return $this->outcome->done($request, $profile, self::NOTHING);
        }
        $save = new SeveralCallSave($etag, $calls, $photo ? 1 : 0);
        if ($change !== null) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->changePerson($token->person->id, $change, $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $this->refusals->forPerson($refused, 'changePerson'), $profile, $upload->bytes);
            }
        }
        if ($values !== []) {
            $refused = $save->call(fn (string $tag): Refusal|string => self::tagOf($this->api->setPersonProfileFields($token->person->id, new SetPersonProfileFieldsRequest($values), $tag)));
            if ($refused !== null) {
                return $this->refusedLater($request, $save, $this->aboveTheFields($this->refusals->forPerson($refused, 'setPersonProfileFields'), $values), $profile, $upload->bytes);
            }
        }
        if ($photo) {
            $sent = $this->sendPhoto($token->person->id, $upload->bytes, $remove, $save->etag());
            if ($sent instanceof ShownRefusal) {
                return $save->fileRefusedAfterSaving($request, $this->outcome, $sent, self::FORM, $profile)
                    ?? $this->outcome->refusedShown($request, $sent, self::FORM, $profile);
            }
            $save->fileSaved($sent);
        }

        return $this->outcome->done($request, $profile, 'Your details were saved.');
    }

    /**
     * The values of the fields the organization defines that the form held, each by its field's key in its
     * type's form; an empty one clears its value. Only a field whose value as drawn what is sent carries under
     * {@see DetailsInput::DRAWN} is read; the page draws none for a field the person may not set, and a post
     * made by hand that carries one is sent on, where the API refuses a field its caller may not set. Every one
     * of them where any was typed otherwise than drawn, and none where none was, or the form drew none.
     *
     * @param  Request  $request  The form.
     * @return list<SetPersonProfileFieldsRequestValues>
     */
    private static function changedValues(Request $request): array
    {
        $sent = $request->request->all();
        $drawn = is_array($sent[DetailsInput::DRAWN] ?? null) ? ($sent[DetailsInput::DRAWN][self::VALUES_FIELD] ?? null) : null;
        if (! is_array($drawn)) {
            return [];
        }
        $values = [];
        $changed = false;
        foreach (FormInput::group($request, self::VALUES_FIELD) as $key => $typed) {
            if (! is_array($typed) || ! is_array($drawn[$key] ?? null)) {
                continue;
            }
            $now = ProfileFieldInput::fromForm($typed);
            $changed = $changed || self::compared($now) !== self::compared(ProfileFieldInput::fromForm($drawn[$key]));
            $values[] = new SetPersonProfileFieldsRequestValues((string) $key, $now);
        }

        return $changed ? $values : [];
    }

    /**
     * A value as it is compared with the one drawn: a list of choices in one order.
     *
     * @param  string|int|float|bool|list<string>|null  $value  The value, in its type's form.
     * @return string|int|float|bool|list<string>|null
     */
    private static function compared(string|int|float|bool|array|null $value): string|int|float|bool|array|null
    {
        if (is_array($value)) {
            sort($value);
        }

        return $value;
    }

    /**
     * The version tag an answer carries, or its refusal.
     *
     * @param  Person|Refusal  $answer  The API's answer.
     */
    private static function tagOf(Person|Refusal $answer): Refusal|string
    {
        return $answer instanceof Refusal ? $answer : $answer->etag;
    }

    /**
     * Where a call of the fields is refused: back to the profile, with the line of what was saved where an
     * earlier call saved ({@see SeveralCallSave::refusedAfterSaving()}), and otherwise as any refusal; in both
     * with what was typed, and a file chosen asked for again beside the photo.
     *
     * @param  Request  $request  The form's request.
     * @param  SeveralCallSave  $save  The calls made so far.
     * @param  ShownRefusal  $shown  The refusal as the person reads it, its fields named as the form names them.
     * @param  string  $profile  The profile, which is the form.
     * @param  string  $bytes  The file chosen, as it came; empty for none.
     */
    private function refusedLater(Request $request, SeveralCallSave $save, ShownRefusal $shown, string $profile, string $bytes): RedirectResponse
    {
        $back = $save->refusedAfterSaving($request, $this->outcome, $shown, self::FORM, $profile)
            ?? $this->outcome->refusedShown($request, $shown, self::FORM, $profile);
        if ($bytes !== '') {
            $this->outcome->alsoAtField(self::FORM, self::PHOTO_FIELD, self::PHOTO_AGAIN);
        }

        return $back;
    }

    /**
     * A refusal of the fields the organization defines, said above their group in the server's words, each
     * field it finds at fault, which it names by its place in what was sent (`values.0.value`), marked on its
     * own input (`values.{key}`).
     *
     * @param  ShownRefusal  $shown  The refusal as a person reads it.
     * @param  list<SetPersonProfileFieldsRequestValues>  $values  The values sent, in the order sent.
     */
    private function aboveTheFields(ShownRefusal $shown, array $values): ShownRefusal
    {
        $fields = [self::VALUES_FIELD => $shown->message];
        foreach ($shown->fields as $name => $message) {
            $place = preg_match('/^values\.(\d+)(\.|$)/', (string) $name, $found) === 1 ? (int) $found[1] : null;
            $key = $place !== null ? ($values[$place] ?? null)?->fieldKey : null;
            if ($key !== null) {
                $fields[self::VALUES_FIELD.'.'.$key] = $message;
            }
        }

        return new ShownRefusal($shown->code, $shown->message, $fields, $shown->permission);
    }

    /**
     * Send the photo, once the calls before it are saved: keep the file chosen, or remove the photo where the
     * tick was set and no file chosen.
     *
     * @param  string  $personId  The person.
     * @param  string  $bytes  The file chosen, as it came; empty for none.
     * @param  bool  $remove  Whether Remove my photo was ticked.
     * @param  string  $etag  The version tag the call before answered, or the form's, which goes with the call.
     * @return ShownRefusal|string The refusal, in the server's words beside the photo; the tag answered, or the
     *                             one sent where nothing was left to remove.
     */
    private function sendPhoto(string $personId, string $bytes, bool $remove, string $etag): ShownRefusal|string
    {
        if ($bytes !== '') {
            $kept = $this->api->setPersonPhoto($personId, $bytes, $etag);

            return $kept instanceof Refusal ? $this->beside($this->refusals->forPerson($kept, 'setPersonPhoto')) : $kept->etag;
        }
        $removed = $this->api->removePersonPhoto($personId, $etag);
        if (! $removed instanceof Refusal) {
            return $removed->etag;
        }

        // No photo they gave is found where their picture is their Gravatar, whose own tick is beside it, or where a
        // tick sent again, from a second tab or after a lost answer, finds it already removed: either way it is done.
        return $removed->error->code === RefusalCode::NotFound->value ? $etag : $this->beside($this->refusals->forPerson($removed, 'removePersonPhoto'));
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
