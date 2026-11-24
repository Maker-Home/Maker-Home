<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\PersonInclude;
use App\ApiClient\ProfileField;
use App\ApiClient\ProfileFieldValue;
use App\ApiClient\ProfileFieldVisibility;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\RecordTags;
use App\Support\Admin\Relationships;
use App\Support\Admin\SeveralCallSave;
use App\Support\Api\ShownRefusal;
use App\Support\IdentityDocuments;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/details/edit`: Edit details, the one form that changes what a person's
 * Details card shows (docs/design.md ADM-2, MEM-1, MEM-13, AGE-1), opened from the card in a modal and a
 * page of its own with script off. It holds the legal name, which only a caller who may correct a person
 * changes and which is drawn disabled for anyone else (D312); the display name, which a caller who may
 * change a person's details changes and which is drawn disabled for anyone else; the date of birth where
 * the read gave it or the caller may correct it, drawn disabled for a caller who may not correct it; and the contact details and
 * the emergency contact where the read gave them, drawn disabled for a caller who may not change them. What the import source is in charge of (the legal name, the date of
 * birth, the email address and the phone) is drawn disabled and marked Imported, so it is not sent
 * (MIG-25). The person is read for the values the form starts from, which it also carries as
 * drawn, so a save sends only what was typed otherwise ({@see ChangePerson}), and whose version tag the
 * form carries ({@see RecordTags}).
 *
 * Where an ID check accepted the legal name (MEM-13), the form asks a reason under it, sent with a changed
 * legal name, and says on which day the check was made where the caller may see the person's checks,
 * which the read includes. On the caller's own record a locked legal name is drawn disabled, since
 * nobody changes their own after their ID check.
 *
 * After the emergency contact, one input for each field the organization defines whose class of the
 * person the read gave the caller (MEM-13), drawn by the field's type (`admin.shared.profileFieldInput`): the fields in use are read here (listProfileFields), not by
 * the person's page, and only where the read gave any such class. Each starts from the value on record,
 * and a field emptied is cleared. A refused read of the fields is drawn in their place.
 *
 * Last, two groups, each saved by the same Save after the fields ({@see ChangePerson}, {@see PersonPhotoInput}):
 * Photo, for a caller who may set it (setPersonPhoto), and Private photo, for a caller who may set it
 * (setPersonPrivatePhoto). The form opens for a caller who may make any call of its fields (ShowPerson's
 * mayEdit), and each field is enabled by its own call. Each shows the picture on record ({@see PersonPictures}),
 * read only for a caller who may change it and read it, the photo only where the read gave the contact details, which are
 * of its class; then the kit's photo field, and under the photo, where the person gave one, the tick that removes
 * it. Nothing removes a private photo. A group the caller may not change is drawn disabled with the kit's
 * sentence, its picture neither read nor drawn. After a later call was refused once an earlier one saved, the
 * form says so above its fields ({@see SeveralCallSave::othersSaved()}).
 */
final readonly class ShowEditDetails
{
    /** The form's title. */
    public const string TITLE = 'Edit details';

    /** How many fields are read: one page, which holds every one in use. */
    public const int FIELDS_READ = 100;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the caller may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  OrganizationTime  $time  The organization's time zone, which the check's day is in.
     * @param  RefusalsForPeople  $refusals  Makes a refused read of the fields fit to show.
     * @param  Factory  $views  Blade.
     * @param  PersonPictures  $pictures  The photo and the private photo on record.
     * @param  AdminFeedback  $feedback  Whether the other changes were saved before a later call was refused.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private OrganizationTime $time,
        private RefusalsForPeople $refusals,
        private Factory $views,
        private PersonPictures $pictures,
        private AdminFeedback $feedback,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $person = $this->api->readPerson($personId, PersonInclude::IdentityChecks->value);
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', self::TITLE);
        }
        $accepting = IdentityDocuments::accepting($person, $person->included?->identityChecks->items ?? []);
        $relationships = Relationships::toPerson($person, $this->access);

        return new Response($this->views->make('admin.people.editDetails', [
            'person' => $person,
            'etag' => RecordTags::forForm($request, ChangePerson::FORM, $person->etag),
            'ownRecord' => $this->access->id() === $person->id,
            'acceptedOn' => $accepting?->checkedAt->setTimezone($this->time->zone())->format('j M Y'),
            'mayCorrectName' => $this->access->mayCall('setPersonLegalName'),
            'mayChangeName' => $this->access->mayCallAs('changePerson', $relationships),
            'mayCorrectBirth' => $this->access->mayCall('changePersonDateOfBirth'),
            'birthShown' => $person->dateOfBirth !== null || $this->access->mayCall('changePersonDateOfBirth'),
            'mayChangeContact' => $this->access->mayCallAs('changePerson', $relationships),
            'ownFields' => $this->ownFields($person),
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'mayChangePhoto' => $this->access->mayCallAs('setPersonPhoto', $relationships),
            'photo' => $this->access->mayCallAs('setPersonPhoto', $relationships) && $this->access->mayCallAs('readPersonPhoto', $relationships) && $person->contactPoints !== null ? $this->pictures->photo($person) : null,
            'photoRemovable' => $this->access->mayCallAs('removePersonPhoto', $relationships) && $person->hasPhoto === true,
            'maySetPrivatePhoto' => $this->access->mayCall('setPersonPrivatePhoto'),
            'privatePhoto' => $this->access->mayCall('setPersonPrivatePhoto') && $this->access->mayCallAs('readPersonPrivatePhoto', $relationships) ? $this->pictures->privatePhoto($person) : null,
        ])->render());
    }

    /**
     * The fields the organization defines that the form draws for this person, each with the value on
     * record as the API answered it, in its type's form, or null for none: those of a class the read gave,
     * in the list's order; or the list's refusal fit to show.
     *
     * @param  Person  $person  The person as read.
     * @return list<array{field: ProfileField, value: string|int|float|bool|array<array-key, mixed>|\stdClass|null}>|ShownRefusal
     */
    private function ownFields(Person $person): array|ShownRefusal
    {
        $given = [
            ProfileFieldVisibility::Name->value => $person->nameFields,
            ProfileFieldVisibility::Profile->value => $person->profileFields,
            ProfileFieldVisibility::Admin->value => $person->adminFields,
        ];
        if (array_filter($given, static fn (?array $values): bool => $values !== null) === []) {
            return [];
        }
        $fields = $this->api->listProfileFields(null, self::FIELDS_READ);
        if ($fields instanceof Refusal) {
            return $this->refusals->forPerson($fields, 'listProfileFields');
        }
        $drawn = [];
        foreach ($fields->items as $field) {
            $visibility = $field->visibility instanceof ProfileFieldVisibility ? $field->visibility->value : $field->visibility;
            $values = $given[$visibility] ?? null;
            if ($values === null) {
                continue;
            }
            $held = array_values(array_filter($values, static fn (ProfileFieldValue $value): bool => $value->fieldKey === $field->key));
            $drawn[] = ['field' => $field, 'value' => $held === [] ? null : $held[0]->value];
        }

        return $drawn;
    }
}
