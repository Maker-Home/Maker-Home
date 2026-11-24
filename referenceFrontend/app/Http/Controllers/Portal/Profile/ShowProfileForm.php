<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Profile;

use App\ApiClient\ApiClient;
use App\ApiClient\FileAnswer;
use App\ApiClient\IdentityCheckList;
use App\ApiClient\Person;
use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldList;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\SignInSecurity\ChangeSignInAddress;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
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
 * `GET /portal/profile/edit`: the form that changes one's own contact details, emergency contact, the
 * values of the fields the organization defines for itself, and photo (docs/design.md POR-9, MEM-13,
 * `readPerson`), a form's own page, which the profile opens in a modal over itself
 * and which is a page of its own with script off. It starts from the record as it is, or, after a
 * refusal, from what was typed. While the old member system still keeps the details, the fields it
 * brings are drawn disabled and the rest can be changed (MIG-25). Where an ID check accepted the
 * legal name (MEM-13), the person's own checks are read for the day of the check that accepted it, which
 * the locked field names. For a person who signs in, the email is drawn disabled and never sent, with a
 * link to the page that changes it, since the email is not one of the details (POR-9, MEM-21).
 *
 * Under the details, More about you (`listProfileFields`): one input for each field in use whose
 * value a person sees of themselves, drawn by the field's type (`admin.shared.profileFieldInput`), those seen wherever their name is and those seen as their contact
 * details are, never the fields admins keep for their own work, each starting from the value on record;
 * where the list is refused, the group says so in the server's words and holds no field. Then the photo: the picture the person is shown by now, small (`readPersonPhoto`, read only
 * where their record says they have one); the field that gives a photo; Remove my photo wherever they have
 * a picture (`hasPhoto`); and, where the organization looks
 * pictures up from Gravatar (`gravatarEnabled`), Use my Gravatar, ticked from `useGravatar`. Where the
 * details were saved and a part after them refused ({@see UpdateProfile::NOT_SAVED}), the form says what
 * was saved and what was not.
 */
final readonly class ShowProfileForm
{
    /** The page's title. */
    public const string TITLE = 'Edit your details';

    /** How many of the organization's fields are read: one page, which holds every one in use. */
    public const int FIELDS_READ = 100;

    /**
     * @param  ApiClient  $api  The API, for the person's own ID checks.
     * @param  PortalPerson  $person  Whose details they are.
     * @param  PortalAnswers  $answers  The page when the API refuses.
     * @param  Session  $session  What the last form left.
     * @param  UrlGenerator  $urls  The profile and where the form is sent.
     * @param  OrganizationTime  $time  The organization's time zone, which the check's day is in, and whether it looks pictures up from Gravatar.
     * @param  AdminFeedback  $feedback  Whether the details were saved and a part after them refused.
     * @param  RefusalsForPeople  $refusals  A refusal of the organization's fields, as the group shows it.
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
        private RefusalsForPeople $refusals,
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
        $fields = $this->api->listProfileFields(null, self::FIELDS_READ);

        return new Response($this->views->make('portal.profile.edit', [
            'person' => $record,
            'own' => true,
            'acceptedOn' => $this->acceptedOn($record),
            'form' => UpdateProfile::FORM,
            'etag' => RecordTags::forForm($request, UpdateProfile::FORM, $record->etag),
            'action' => $this->urls->route('portal.profile.update'),
            'back' => $profile,
            'changeEmail' => $this->urls->route('portal.security.signInAddress', [ChangeSignInAddress::FROM_FIELD => ChangeSignInAddress::FROM_PROFILE]),
            'faults' => FormFaults::fromSession($this->session),
            'photo' => $photo instanceof FileAnswer ? PictureData::of($photo) : null,
            'photoRemovable' => $record->hasPhoto === true,
            'gravatarOffered' => $this->time->organization()?->gravatarEnabled === true,
            'moreFields' => $fields instanceof ProfileFieldList ? self::fieldsOfTheirOwn($fields->items) : [],
            'moreRefused' => $fields instanceof Refusal ? $this->refusals->forPerson($fields, 'listProfileFields') : null,
            'moreValues' => self::values($record),
            'notSaved' => $this->feedback->kept(UpdateProfile::NOT_SAVED)['words'] ?? null,
        ])->render());
    }

    /**
     * The fields whose value a person sees of themselves, in the list's order.
     *
     * @param  list<ProfileField>  $fields  The fields in use.
     * @return list<ProfileField>
     */
    private static function fieldsOfTheirOwn(array $fields): array
    {
        return array_values(array_filter($fields, static fn (ProfileField $field): bool => $field->visibility === ProfileFieldVisibility::Name || $field->visibility === ProfileFieldVisibility::Profile));
    }

    /**
     * The person's values of the organization's fields on record, by the field's key, each as the API
     * answered it, in its type's form.
     *
     * @param  Person  $record  Their own record.
     * @return array<string, string|int|float|bool|array<array-key, mixed>|\stdClass|null>
     */
    private static function values(Person $record): array
    {
        $values = [];
        foreach ([...($record->nameFields ?? []), ...($record->profileFields ?? [])] as $value) {
            $values[$value->fieldKey] = $value->value;
        }

        return $values;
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
