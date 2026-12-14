<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AddGuardianRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\CreatePersonRequest;
use App\ApiClient\Omitted;
use App\ApiClient\PersonReference;
use App\ApiClient\Refusal;
use App\ApiClient\SetPersonProfileFieldsRequest;
use App\Enums\PageReason;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Kit\FileUploads;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people`: make a record for a person (docs/design.md MEM-1, MEM-14, createPerson). The new
 * person's page then shows the people already on record whom the API says they look like, as a warning
 * with a way to review a merge: it is not a refusal. The form carries the idempotency key its page drew,
 * so a second press, or a press again after an answer whose outcome is not known, makes no second person
 * (API-4, R64). The legal name is sent as typed, and the display name only where one was typed, since
 * the API makes it a copy of the legal name when it is left out (MEM-13). The note admins keep on the person
 * (ADM-2) is sent with it where one was typed, its ends of line as line feeds.
 *
 * Made, as the person's page sends them and each with the version tag the call before answered: the photo
 * and the private photo where a picture was chosen ({@see PersonPhotoInput}), and the organization's own
 * fields typed (setPersonProfileFields); then the guardian named in the form's Guardian group is tied to them (addGuardian, AGE-8), as the person's page adds
 * one. A picture that did not arrive is refused before anything is sent. The browser goes to the new person's
 * page, saying "Created. {name} is on the roll."; where any of them is refused after the person was made, the
 * rest is still sent, and that page draws the first refusal beside its own card, a picture's or a field's on
 * the Details section and the guardian's on the Guardians card, and says that the person was made. Where a
 * field's value was refused, what was typed is drawn again there, to be saved with Save.
 */
#[RespondsWith(PageReason::OtherAddress)]
final readonly class CreatePerson
{
    /** The form's name on its page. */
    public const string FORM = 'create';

    /** The name the people the new person looks like are kept under for their page. */
    public const string LOOKS_LIKE = 'looksLike';

    /** Where the session holds them for that page. */
    public const string LOOKS_LIKE_KEY = AdminFeedback::KEPT.'.'.self::LOOKS_LIKE;

    /** The field of the Guardian group, the guardian's id. */
    public const string GUARDIAN_FIELD = 'guardianPersonId';

    /** The age from which a person needs no guardian (AGE-8): the Guardian group stands for a person under it. */
    public const int ADULT_AGE = 18;

    /** The hint under the date of birth. */
    public const string BIRTH_HINT = 'Under 18, name their guardian below.';

    /** What happens next, the one line beside the form. */
    public const string NEXT_OPENS = 'Assign a membership and the orientation on the next screen, after Create.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  FileUploads  $uploads  The one reader of the photo chosen.
     * @param  CurrentPerson  $access  Whether the caller may set a photo.
     * @param  RefusalsForPeople  $refusals  A refusal of a call after the create as a person reads it.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private FileUploads $uploads,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $form = $this->urls->route('admin.people.create');
        $photo = PersonPhotoInput::photo($request, ! $this->access->knownNotPermitted('setPersonPhoto'), $this->uploads);
        $privatePhoto = PersonPhotoInput::privatePhoto($request, ! $this->access->knownNotPermitted('setPersonPrivatePhoto'), $this->uploads);
        $early = $photo->refusedBeforeSending() ?? $privatePhoto->refusedBeforeSending();
        if ($early !== null) {
            return $this->outcome->refused($request, $early, 'createPerson', self::FORM, $form);
        }
        $input = new PersonInput($request);
        $made = $this->api->createPerson(new CreatePersonRequest(
            legalName: $input->text('legalName'),
            displayName: $input->textOrNone('displayName') ?? Omitted::Field,
            email: $input->textOrNone('email'),
            phone: $input->textOrNone('phone'),
            postalAddress: $input->postalAddress(),
            emergencyContact: $input->emergencyContact(),
            dateOfBirth: $input->textOrNone('dateOfBirth'),
            note: ChangePerson::noteChange($request, $input)->text ?? Omitted::Field,
        ), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            $photo->chooseAgain($this->outcome, self::FORM);
            $privatePhoto->chooseAgain($this->outcome, self::FORM);

            return $this->outcome->refused($request, $made, 'createPerson', self::FORM, $form);
        }
        $this->outcome->keep(self::LOOKS_LIKE, array_map(static fn (PersonReference $person): array => $person->toArray(), $made->possibleDuplicates));
        $personId = $made->person->id;
        $page = $this->pages->person($personId);
        $created = 'Created. '.$made->person->displayName.' is on the roll.';
        // Each of the person's own groups in turn, each with the tag the call before answered; a refusal is kept
        // and the rest still sent, so the first refusal is shown on the person's page once all are.
        $etag = $made->person->etag;
        $refused = null;
        $typedLost = false;
        if ($photo->bytes !== '') {
            $set = $this->api->setPersonPhoto($made->person->id, $photo->bytes, $etag);
            if ($set instanceof Refusal) {
                $refused = $photo->besideField($this->refusals->forPerson($set, 'setPersonPhoto'));
            } else {
                $etag = $set->etag;
            }
        }
        if ($privatePhoto->bytes !== '') {
            $set = $this->api->setPersonPrivatePhoto($made->person->id, $privatePhoto->bytes, $etag);
            if ($set instanceof Refusal) {
                $refused ??= $privatePhoto->besideField($this->refusals->forPerson($set, 'setPersonPrivatePhoto'));
            } else {
                $etag = $set->etag;
            }
        }
        $values = $input->profileFieldsChange();
        if ($values !== []) {
            $set = $this->api->setPersonProfileFields($made->person->id, new SetPersonProfileFieldsRequest($values), $etag);
            if ($set instanceof Refusal) {
                $refused ??= $this->refusals->forPerson(ChangePerson::byField($set, $values), 'setPersonProfileFields');
                $typedLost = true;
            }
        }
        $guardianId = $input->textOrNone(self::GUARDIAN_FIELD);
        $guardian = $guardianId === null ? null : $this->api->addGuardian($personId, new AddGuardianRequest($guardianId));
        $guardianRefused = $guardian instanceof Refusal ? $this->refusals->forPerson($guardian, 'addGuardian') : null;
        if ($refused !== null) {
            // What was typed is put back where a field's value was refused, so it can be saved again there.
            return $this->outcome->partlyDone($request, $refused, ChangePerson::FORM, $page, $created.($guardianRefused === null ? '' : ' The guardian was not added: '.$guardianRefused->message), $typedLost,
                [IdempotencyKeys::FIELD, PersonInput::DRAWN, self::GUARDIAN_FIELD]);
        }
        if ($guardianRefused !== null) {
            return $this->outcome->refusedShown($request, $guardianRefused, 'guardians', $page, []);
        }

        return $this->outcome->to($page);
    }
}
