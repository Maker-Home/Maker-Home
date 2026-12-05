<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AddGuardianRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\CreatePersonRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Reference;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Api\ShownRefusal;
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
 * the API makes it a copy of the legal name when it is left out (MEM-13).
 *
 * Made, the person's photo is sent where a picture was chosen, as the person's page sends it
 * ({@see PersonPhotoInput}, with the version tag the new record carries), and then the guardian named in the
 * form's Guardian group is tied to them (addGuardian, AGE-8), as the person's page adds one. A photo that did
 * not arrive is refused before anything is sent. The browser goes to the new person's page, saying
 * "Created. {name} is on the roll."; where the photo or the guardian is refused after the person was made,
 * that page draws the refusal beside its own card, the photo on the Details tab and the guardian on the
 * Guardians card, and says that the person was made.
 */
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

    /** What happens next, the first line beside the form. */
    public const string NEXT_OPENS = "Create opens the person's page. From there: assign a membership, record agreements, register them for a class.";

    /** What happens next, the second line. */
    public const string NEXT_SIGN_IN = 'They get no sign-in. One can be given from their page.';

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
        $early = $photo->refusedBeforeSending();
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
        ), FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            $photo->chooseAgain($this->outcome, self::FORM);

            return $this->outcome->refused($request, $made, 'createPerson', self::FORM, $form);
        }
        $this->outcome->keep(self::LOOKS_LIKE, array_map(static fn (Reference $person): array => $person->toArray(), $made->possibleDuplicates));
        $personId = $made->person->id;
        $page = $this->pages->person($personId);
        $created = 'Created. '.$made->person->displayName.' is on the roll.';
        $photoSent = $photo->sendChosen($made->person->id, $made->person->etag, $this->api, $this->refusals);
        $guardianId = $input->textOrNone(self::GUARDIAN_FIELD);
        $guardian = $guardianId === null ? null : $this->api->addGuardian($personId, new AddGuardianRequest($guardianId));
        $guardianRefused = $guardian instanceof Refusal ? $this->refusals->forPerson($guardian, 'addGuardian') : null;
        if ($photoSent instanceof ShownRefusal) {
            return $this->outcome->partlyDone($request, $photoSent, ChangePerson::FORM, $page, $created.($guardianRefused === null ? '' : ' The guardian was not added: '.$guardianRefused->message), false);
        }
        if ($guardianRefused !== null) {
            return $this->outcome->refusedShown($request, $guardianRefused, 'guardians', $page, []);
        }

        return $this->outcome->done($request, $page, $created);
    }
}
