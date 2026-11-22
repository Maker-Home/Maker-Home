<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Kit\FileUploads;
use App\Support\Portal\ChoicesRefusals;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PATCH /portal/profile`: change one's own details and photo with the form's one Save (docs/design.md
 * POR-9, MEM-13). The contact details, the emergency contact and Use my Gravatar go first, as one change
 * (`changePerson`), each part as the form holds it, a part left empty as none. Once they are saved, the
 * photo: a file chosen is kept as the person's photo (`setPersonPhoto`), its bytes as they came, which the
 * API reads the type of and refuses where it is no picture it takes, or too large; or, where Remove my
 * photo was ticked and no file chosen, the photo is removed (`removePersonPhoto`). A file chosen with the
 * tick set is kept: the new photo wins. Each call goes with the version tag of the record the form was
 * drawn with, the photo's with the one the change answered ({@see RecordTags}).
 *
 * A refusal of the change goes back to the form's own page ({@see ShowProfileForm}) in the API's words, with
 * what was typed, each field at fault marked, and nothing of the photo sent; a file that did not arrive is
 * refused before anything is sent. Where the details were saved and the photo was then refused, the form
 * is drawn again with the details as saved, saying so ({@see PHOTO_NOT_SAVED}), and the refusal in the
 * server's words beside the photo. A change saved goes to the profile, which says so. The frontend keeps
 * nothing of the file, and takes it out of the request, so it is never put back as old input.
 */
final readonly class UpdateProfile
{
    /** The form's name on the profile page. */
    public const string FORM = 'details';

    /** The field of the picture chosen. */
    public const string PHOTO_FIELD = 'photo';

    /** The tick that removes the person's photo. */
    public const string REMOVE_FIELD = 'removePhoto';

    /** The name under which the form is told the details were saved and the photo was refused. */
    public const string PHOTO_NOT_SAVED = 'profilePhotoNotSaved';

    /** What the form then says above its fields. */
    public const string PHOTO_NOT_SAVED_WORDS = 'Your details were saved. Your photo was not saved.';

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
        $photo = $this->sendPhoto($token->personId, $upload->bytes, FormInput::ticked($request, self::REMOVE_FIELD), $etag);
        if ($photo instanceof ShownRefusal) {
            $this->feedback->refused($photo, self::FORM);
            $this->feedback->keep(self::PHOTO_NOT_SAVED, ['saved' => '1']);

            return new RedirectResponse($backTo, 303);
        }

        return $this->outcome->done($request, $this->urls->route('portal.profile'), 'Your details were saved.');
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
