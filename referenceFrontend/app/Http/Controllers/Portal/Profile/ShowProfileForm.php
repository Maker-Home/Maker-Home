<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\IdentityCheckList;
use App\ApiClient\Person;
use App\ApiClient\PhotoSource;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormFaults;
use App\Support\Admin\RecordTags;
use App\Support\IdentityDocuments;
use App\Support\Portal\PictureData;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/profile/edit`: the form that changes one's own contact details, emergency contact and
 * photo (docs/design.md POR-9, MEM-13, `readPerson`), a form's own page, which the profile opens in a modal over itself
 * and which is a page of its own with script off. It starts from the record as it is, or, after a
 * refusal, from what was typed. While the old member system still keeps the details, the fields it
 * brings are drawn disabled and the rest can be changed (MIG-25). Where an ID check accepted the
 * legal name (MEM-13), the person's own checks are read for the day of the check that accepted it, which
 * the locked field names.
 *
 * Under the details, the photo: the picture the person is shown by now, small (`readPersonPhoto`, read only
 * where their record says they have one), marked where it is their Gravatar (`photoSource`); the field that
 * gives a photo; Remove my photo where the photo is one they gave; and, where the organization looks
 * pictures up from Gravatar (`gravatarEnabled`), Use my Gravatar, ticked from `useGravatar`. Where the
 * details were saved and the photo refused ({@see UpdateProfile::PHOTO_NOT_SAVED}), the form says so.
 */
final readonly class ShowProfileForm
{
    /** The page's title. */
    public const string TITLE = 'Edit your details';

    /**
     * @param  ApiClient  $api  The API, for the person's own ID checks.
     * @param  PortalPerson  $person  Whose details they are.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  OrganizationTime  $time  The organization's time zone, which the check's day is in, and whether it looks pictures up from Gravatar.
     * @param  AdminFeedback  $feedback  Whether the details were saved and the photo refused.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private Session $session,
        private UrlGenerator $urls,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     */
    public function __invoke(Request $request): Response
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $profile = $this->urls->route('portal.profile');
        $photo = $record->hasPhoto === true ? $this->api->readPersonPhoto($record->id) : null;

        return new Response($this->views->make('portal.profile.edit', [
            'person' => $record,
            'own' => true,
            'acceptedOn' => $this->acceptedOn($record),
            'form' => UpdateProfile::FORM,
            'etag' => RecordTags::forForm($request, UpdateProfile::FORM, $record->etag),
            'action' => $this->urls->route('portal.profile.update'),
            'back' => $profile,
            'faults' => FormFaults::fromSession($this->session),
            'photo' => $photo instanceof FileAnswer ? PictureData::of($photo) : null,
            'photoFromGravatar' => $record->photoSource === PhotoSource::Gravatar,
            'photoRemovable' => $record->hasPhoto === true && $record->photoSource !== PhotoSource::Gravatar,
            'gravatarOffered' => $this->time->organization()?->gravatarEnabled === true,
            'photoNotSaved' => $this->feedback->kept(UpdateProfile::PHOTO_NOT_SAVED) !== null,
        ])->render());
    }

    /**
     * The day, in the organization's time zone, of the ID check that accepted the person's legal name:
     * null where it is not locked, or their checks could not be read.
     *
     * @param  Person  $record  The person's own record.
     */
    private function acceptedOn(Person $record): ?string
    {
        if ($record->legalNameLocked !== true) {
            return null;
        }
        $checks = $this->api->listIdentityChecks($record->id);

        return $checks instanceof IdentityCheckList
            ? IdentityDocuments::accepting($record, $checks->items)?->checkedAt->setTimezone($this->time->zone())->format('j M Y')
            : null;
    }
}
